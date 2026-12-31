<?php

declare(strict_types=1);

namespace App\Payments\Controller;

use App\Account\Entity\Teacher;
use App\Courses\Repository\EnrollmentRepository;
use App\Credits\Form\GrantData;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\ReadModel\PassHolders;
use App\Payments\ReadModel\Payments;
use App\Payments\Service\PaymentReview;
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
 * What the teacher decides about one received payment. Every action is a POST that answers 303 to
 * the payments page with a message; undo and the choice of another student have pages of their own. A foreign or
 * unknown payment or enrollment answers 404.
 *
 * Template variables: `payment` PaymentRow; `payments/choose.html.twig` also `holders` list<PassHolder>.
 */
#[IsGranted('ROLE_TEACHER')]
#[Route('/payments/received/{id}', requirements: ['id' => Requirement::UUID])]
final class ReceivedPaymentController extends AbstractController
{
    public function __construct(
        private readonly PaymentReview $review,
        private readonly Payments $payments,
        private readonly PassHolders $holders,
        private readonly EnrollmentRepository $enrollments,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Another student than the suggested one, or another number of lessons.
     */
    #[Route('/choose', name: 'payments_choose', methods: ['GET'])]
    public function choose(#[CurrentUser] Teacher $teacher, Uuid $id): Response
    {
        $payment = $this->payments->find($teacher, $id) ?? throw $this->createNotFoundException();
        $holders = $this->holders->forTeacher($teacher);
        if (BankPaymentStatus::Review !== $payment->status || $payment->amount <= 0 || [] === $holders) {
            return $this->refuse('payments.refused.already_decided');
        }

        return $this->render('payments/choose.html.twig', ['payment' => $payment, 'holders' => $holders]);
    }

    /**
     * `enrollment`: whose pass it is; `lessons`: other than usual, empty for the usual pass.
     */
    #[Route('/credit', name: 'payments_credit', methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function credit(#[CurrentUser] Teacher $teacher, Uuid $id, Request $request): Response
    {
        $enrollmentId = $request->request->getString('enrollment');
        $lessons = trim($request->request->getString('lessons'));
        $count = '' === $lessons ? null : filter_var($lessons, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => GrantData::OTHER_MAX]]);

        if (!Uuid::isValid($enrollmentId)) {
            return $this->refuse('review.choose_student', back: ['payments_choose', ['id' => $id]]);
        }
        if (false === $count) {
            return $this->refuse('review.lessons_out_of_range', ['max' => GrantData::OTHER_MAX], ['payments_choose', ['id' => $id]]);
        }
        $enrollment = $this->enrollments->findOwned($teacher, Uuid::fromString($enrollmentId)) ?? throw $this->createNotFoundException();
        $student = $enrollment->getStudent();

        return $this->decide(
            fn () => $this->review->creditTo($teacher, $id, $enrollment->getId(), $count),
            $this->trans('review.done.credited', ['name' => $student->getFirstName().' '.$student->getLastName(), 'course' => $enrollment->getCourse()->getName()]),
        );
    }

    #[Route('/added', name: 'payments_added', methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function added(#[CurrentUser] Teacher $teacher, Uuid $id): Response
    {
        return $this->decide(fn () => $this->review->belongsToAddedPass($teacher, $id), $this->trans('review.done.added'));
    }

    #[Route('/dismiss', name: 'payments_dismiss', methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function dismiss(#[CurrentUser] Teacher $teacher, Uuid $id): Response
    {
        return $this->decide(fn () => $this->review->dismiss($teacher, $id), $this->trans('review.done.dismissed'));
    }

    #[Route('/undo', name: 'payments_undo', methods: ['GET'])]
    public function confirmUndo(#[CurrentUser] Teacher $teacher, Uuid $id): Response
    {
        $payment = $this->payments->find($teacher, $id) ?? throw $this->createNotFoundException();
        if (BankPaymentStatus::Review === $payment->status) {
            return $this->refuse('payments.refused.already_decided');
        }

        return $this->render('payments/undo.html.twig', ['payment' => $payment]);
    }

    /**
     * `state`: what the page showed.
     */
    #[Route('/undo', name: 'payments_undo_save', methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function undo(#[CurrentUser] Teacher $teacher, Uuid $id, Request $request): Response
    {
        return $this->decide(fn () => $this->review->undo($teacher, $id, $request->request->getString('state')), $this->trans('undo.done'));
    }

    /**
     * @param callable(): void $action
     */
    private function decide(callable $action, string $done): Response
    {
        try {
            $action();
        } catch (PaymentNotFound) {
            throw $this->createNotFoundException();
        } catch (InvalidPaymentAction $refusal) {
            return $this->refuse('payments.refused.'.$refusal->reason);
        }
        $this->addFlash('success', $done);

        return $this->redirectToRoute('payments_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, int|string>           $parameters
     * @param array{string, array<string, mixed>} $back       route and its parameters
     */
    private function refuse(string $key, array $parameters = [], array $back = ['payments_index', []]): Response
    {
        $this->addFlash('error', $this->trans($key, $parameters));

        return $this->redirectToRoute($back[0], $back[1], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'payments');
    }
}
