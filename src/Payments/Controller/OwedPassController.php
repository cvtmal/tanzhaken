<?php

declare(strict_types=1);

namespace App\Payments\Controller;

use App\Account\Entity\Teacher;
use App\Courses\Repository\EnrollmentRepository;
use App\Credits\Entity\CreditGrant;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\ReadModel\OpenPasses;
use App\Payments\ReadModel\OpenPassRow;
use App\Payments\Service\PassRenewals;
use App\Shared\Audit\ActorType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The two actions on a student who owes the next pass: the payment link to send, and "paid another
 * way" (cash, TWINT). Both are pages of their own, so they work without JavaScript. A foreign or
 * unknown enrollment answers 404; one that no longer owes a pass goes back to the list with a message.
 *
 * Template variables: `row` OpenPassRow.
 */
#[IsGranted('ROLE_TEACHER')]
final class OwedPassController extends AbstractController
{
    public function __construct(
        private readonly EnrollmentRepository $enrollments,
        private readonly OpenPasses $openPasses,
        private readonly PassRenewals $renewals,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/payments/passes/{enrollmentId}/link', name: 'payments_link', requirements: ['enrollmentId' => Requirement::UUID], methods: ['GET'])]
    public function link(#[CurrentUser] Teacher $teacher, Uuid $enrollmentId): Response
    {
        $row = $this->row($teacher, $enrollmentId);
        if (null === $row?->token) {
            return $this->noLongerOwed();
        }

        return $this->render('payments/link.html.twig', ['row' => $row]);
    }

    /**
     * Asks for the pass (as a check-in would), so that there is a link to send.
     */
    #[Route('/payments/passes/{enrollmentId}/link', name: 'payments_link_create', requirements: ['enrollmentId' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function createLink(#[CurrentUser] Teacher $teacher, Uuid $enrollmentId): Response
    {
        if (null === $this->row($teacher, $enrollmentId) || null === $this->renewals->offerFor($teacher, $enrollmentId, ActorType::Teacher)) {
            return $this->noLongerOwed();
        }

        return $this->redirectToRoute('payments_link', ['enrollmentId' => $enrollmentId], Response::HTTP_SEE_OTHER);
    }

    #[Route('/payments/passes/{enrollmentId}/paid', name: 'payments_settle', requirements: ['enrollmentId' => Requirement::UUID], methods: ['GET'])]
    public function confirmPaid(#[CurrentUser] Teacher $teacher, Uuid $enrollmentId): Response
    {
        $row = $this->row($teacher, $enrollmentId);

        return null === $row ? $this->noLongerOwed() : $this->render('payments/settle.html.twig', ['row' => $row]);
    }

    /**
     * The page sends the balance it showed. A second tap finds another balance and adds nothing,
     * also for a student who owes more than one pass.
     */
    #[Route('/payments/passes/{enrollmentId}/paid', name: 'payments_settle_save', requirements: ['enrollmentId' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function paid(#[CurrentUser] Teacher $teacher, Uuid $enrollmentId, Request $request): Response
    {
        $row = $this->row($teacher, $enrollmentId);
        if (null === $row || (string) $row->balance !== $request->request->getString('balance')) {
            return $this->noLongerOwed();
        }
        $note = mb_substr(trim($request->request->getString('note')), 0, CreditGrant::NOTE_MAX);
        try {
            $grant = $this->renewals->settleByHand($teacher, $enrollmentId, '' === $note ? $this->trans('settle.default_note') : $note, $row->balance);
            $this->addFlash('success', $this->trans('settle.done', [
                'count' => $grant->getQuantity(),
                'name' => $row->firstName.' '.$row->lastName,
                'course' => $row->courseName,
            ]));
        } catch (PaymentNotFound) {
            throw $this->createNotFoundException();
        } catch (InvalidPaymentAction $refusal) {
            $this->addFlash('error', $this->trans('payments.refused.'.$refusal->reason));
        }

        return $this->redirectToRoute('payments_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The teacher's own enrollment as a row of the list; null when it owes nothing.
     */
    private function row(Teacher $teacher, Uuid $enrollmentId): ?OpenPassRow
    {
        if (null === $this->enrollments->findOwned($teacher, $enrollmentId)) {
            throw $this->createNotFoundException();
        }
        foreach ($this->openPasses->forTeacher($teacher) as $row) {
            if ($row->enrollmentId->equals($enrollmentId)) {
                return $row;
            }
        }

        return null;
    }

    private function noLongerOwed(): Response
    {
        $this->addFlash('info', $this->trans('owing.changed'));

        return $this->redirectToRoute('payments_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'payments');
    }
}
