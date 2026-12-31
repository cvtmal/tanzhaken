<?php

declare(strict_types=1);

namespace App\Payments\Controller;

use App\Account\Entity\Teacher;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\UnreadableStatement;
use App\Payments\Form\UploadType;
use App\Payments\ReadModel\LastImport;
use App\Payments\ReadModel\OpenPasses;
use App\Payments\ReadModel\OpenPassRow;
use App\Payments\ReadModel\PassHolders;
use App\Payments\ReadModel\Payments;
use App\Payments\Service\PaymentSettings;
use App\Payments\Service\StatementImports;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The payments page: upload the bank's file, decide what the program was not sure about, see who
 * still owes and what was credited. The upload answers 303 to the page with a report; the files
 * are read from PHP's temporary upload and never kept.
 *
 * Template variables of `payments/index.html.twig`: `profile` PaymentProfile|null (null: never set
 * up; disabled: switched off; both show the way to the settings only); while renewals are on also
 * `upload_form` (UploadType), `report` (see upload()) or null, `last_import` \DateTimeImmutable|null,
 * `to_review` / `credited` / `dismissed` list<PaymentRow>, `owing` list<OpenPassRow>, `asked`
 * array<string, OpenPassRow> (the same rows by enrollment id), `creditable`
 * array<string, int> (its keys: the enrollments a pass can be added to).
 */
#[IsGranted('ROLE_TEACHER')]
final class PaymentsController extends AbstractController
{
    private const REPORT = 'payments_report';

    public function __construct(
        private readonly PaymentSettings $settings,
        private readonly Payments $payments,
        private readonly OpenPasses $openPasses,
        private readonly PassHolders $holders,
        private readonly LastImport $lastImport,
    ) {
    }

    #[Route('/payments', name: 'payments_index', methods: ['GET'])]
    public function index(#[CurrentUser] Teacher $teacher, Request $request): Response
    {
        return $this->page($teacher, $request, $this->uploadForm());
    }

    #[Route('/payments/upload', name: 'payments_upload', methods: ['POST'])]
    public function upload(#[CurrentUser] Teacher $teacher, Request $request, StatementImports $imports): Response
    {
        $form = $this->uploadForm();
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->page($teacher, $request, $form);
        }

        /** @var list<UploadedFile> $files */
        $files = $form->get('files')->getData();
        $report = ['files' => 0, 'credited' => 0, 'to_review' => 0, 'already' => 0, 'other' => 0, 'unreadable' => 0, 'refused' => []];
        try {
            $results = $imports->importAll($teacher, array_map(static fn (UploadedFile $file): string => $file->getContent(), $files));
        } catch (InvalidPaymentAction) {
            // Renewals are off: the page says so and leads to the settings.
            return $this->redirectToRoute('payments_index', [], Response::HTTP_SEE_OTHER);
        }
        foreach ($results as $i => $one) {
            if ($one instanceof UnreadableStatement) {
                $report['refused'][] = ['name' => mb_scrub($files[$i]->getClientOriginalName(), 'UTF-8'), 'reason' => $one->reason];
                continue;
            }
            ++$report['files'];
            $report['credited'] += $one->credited;
            $report['to_review'] += $one->toReview;
            $report['already'] += $one->alreadyImported;
            $report['other'] += $one->otherIncome;
            $report['unreadable'] += $one->unreadable;
        }
        $this->addFlash(self::REPORT, $report);

        return $this->redirectToRoute('payments_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Passing the form (not its view) makes render() answer 422 when a submitted one is invalid.
     *
     * @param FormInterface<mixed> $form
     */
    private function page(Teacher $teacher, Request $request, FormInterface $form): Response
    {
        $profile = $this->settings->profile($teacher);
        if (null === $profile || !$profile->isEnabled()) {
            return $this->render('payments/index.html.twig', ['profile' => $profile]);
        }
        $owing = $this->openPasses->forTeacher($teacher);

        return $this->render('payments/index.html.twig', [
            'profile' => $profile,
            'upload_form' => $form,
            'report' => $this->takeReport($request),
            'last_import' => $this->lastImport->at($teacher),
            'to_review' => $this->payments->toReview($teacher),
            'credited' => $this->payments->credited($teacher),
            'dismissed' => $this->payments->dismissed($teacher),
            'owing' => $owing,
            'asked' => array_combine(array_map(static fn (OpenPassRow $row): string => $row->enrollmentId->toRfc4122(), $owing), $owing),
            'creditable' => array_flip(array_column($this->holders->forTeacher($teacher), 'enrollmentId')),
        ]);
    }

    /**
     * Taken out before the layout prints the text flashes.
     */
    private function takeReport(Request $request): mixed
    {
        $session = $request->getSession();

        return $session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag()->get(self::REPORT)[0] ?? null : null;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function uploadForm(): FormInterface
    {
        return $this->createForm(UploadType::class, null, ['action' => $this->generateUrl('payments_upload')]);
    }
}
