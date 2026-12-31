<?php

declare(strict_types=1);

namespace App\Payments\Controller;

use App\Account\Entity\Teacher;
use App\Courses\ReadModel\CourseOverview;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\Form\CoursePriceData;
use App\Payments\Form\CoursePricesType;
use App\Payments\Form\Price;
use App\Payments\Form\SettingsData;
use App\Payments\Form\SettingsType;
use App\Payments\Service\PaymentSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where the teacher is paid, what a pass costs, courses with a price of their own, and the switch.
 * Saving the settings switches renewals on. An invalid form renders the page again with 422.
 *
 * Template variables of `payments/settings.html.twig`: `profile` PaymentProfile|null, `form`
 * (SettingsType), `prices_form` (CoursePricesType) or null before the first save or without an
 * active course. `payments/switch_off.html.twig` has none.
 */
#[IsGranted('ROLE_TEACHER')]
final class PaymentSettingsController extends AbstractController
{
    public function __construct(
        private readonly PaymentSettings $settings,
        private readonly CourseOverview $courses,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/payments/settings', name: 'payments_settings', methods: ['GET', 'POST'])]
    public function settings(#[CurrentUser] Teacher $teacher, Request $request): Response
    {
        $profile = $this->settings->profile($teacher);
        $data = null === $profile ? SettingsData::forNew($teacher) : SettingsData::fromProfile($profile);
        $form = $this->createForm(SettingsType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $wasOn = $profile?->isEnabled() ?? false;
            $this->settings->save($teacher, $data->toProfileData());

            return $this->done($wasOn ? 'settings.saved' : 'settings.switched_on', 'payments_index');
        }

        return $this->render('payments/settings.html.twig', [
            'profile' => $profile,
            'form' => $form,
            'prices_form' => $this->pricesForm($teacher, $profile),
        ]);
    }

    /**
     * Saves only the courses whose values differ from what is stored. A course id that is not one
     * of the teacher's active courses answers 404.
     */
    #[Route('/payments/settings/courses', name: 'payments_course_prices', methods: ['POST'])]
    public function coursePrices(#[CurrentUser] Teacher $teacher, Request $request): Response
    {
        $profile = $this->settings->profile($teacher);
        $form = $this->pricesForm($teacher, $profile);
        if (null === $profile || null === $form) {
            throw $this->createNotFoundException();
        }
        $form->handleRequest($request);
        if ([] !== $form->get('courses')->getExtraData()) {
            throw $this->createNotFoundException();
        }
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->render('payments/settings.html.twig', [
                'profile' => $profile,
                'form' => $this->createForm(SettingsType::class, SettingsData::fromProfile($profile), ['action' => $this->generateUrl('payments_settings')]),
                'prices_form' => $form,
            ]);
        }

        $stored = $this->settings->coursePrices($profile);
        /** @var array<string, CoursePriceData> $courses */
        $courses = $form->get('courses')->getData();
        try {
            foreach ($courses as $courseId => $data) {
                [$lessons, $amount] = $this->ownPrice($data, $profile);
                $now = $stored[$courseId] ?? null;
                $isSame = null === $now
                    ? null === $lessons && null === $amount
                    : $now->lessons === ($lessons ?? $profile->getLessons()) && $now->amount === ($amount ?? $profile->getAmount());
                if (!$isSame || (null !== $now && null === $lessons && null === $amount)) {
                    $this->settings->setCoursePrice($teacher, Uuid::fromString($courseId), $lessons, $amount);
                }
            }
        } catch (PaymentNotFound|InvalidPaymentAction) {
            throw $this->createNotFoundException();
        }

        return $this->done('settings.courses.saved', 'payments_settings');
    }

    #[Route('/payments/settings/off', name: 'payments_switch_off', methods: ['GET'])]
    public function confirmSwitchOff(#[CurrentUser] Teacher $teacher): Response
    {
        return null === $this->settings->enabledProfile($teacher)
            ? $this->redirectToRoute('payments_settings', [], Response::HTTP_SEE_OTHER)
            : $this->render('payments/switch_off.html.twig');
    }

    #[Route('/payments/settings/off', name: 'payments_switch_off_save', methods: ['POST'])]
    #[IsCsrfTokenValid('payments')]
    public function switchOff(#[CurrentUser] Teacher $teacher): Response
    {
        $this->settings->disable($teacher);

        return $this->done('settings.off.done', 'payments_index');
    }

    /**
     * The course's own lessons and amount; both null when nothing differs from the usual pass, so
     * that the course follows later changes of it.
     *
     * @return array{?int, ?int}
     */
    private function ownPrice(CoursePriceData $data, PaymentProfile $profile): array
    {
        $lessons = $data->lessons;
        $amount = Price::cents((string) $data->price);

        return ($lessons ?? $profile->getLessons()) === $profile->getLessons() && ($amount ?? $profile->getAmount()) === $profile->getAmount()
            ? [null, null]
            : [$lessons, $amount];
    }

    /**
     * @return FormInterface<mixed>|null
     */
    private function pricesForm(Teacher $teacher, ?PaymentProfile $profile): ?FormInterface
    {
        $cards = null === $profile ? [] : $this->courses->forTeacher($teacher);
        if (null === $profile || [] === $cards) {
            return null;
        }
        $stored = $this->settings->coursePrices($profile);
        $courses = [];
        foreach ($cards as $card) {
            $data = new CoursePriceData($card->name);
            $own = $stored[$card->id->toRfc4122()] ?? null;
            if (null !== $own) {
                $data->lessons = $own->lessons;
                $data->price = Price::typed($own->amount);
            }
            $courses[$card->id->toRfc4122()] = $data;
        }

        return $this->createForm(CoursePricesType::class, ['courses' => $courses], [
            'action' => $this->generateUrl('payments_course_prices'),
            'usual_price' => Price::typed($profile->getAmount()),
            'usual_lessons' => $profile->getLessons(),
        ]);
    }

    private function done(string $message, string $route): Response
    {
        $this->addFlash('success', $this->translator->trans($message, [], 'payments'));

        return $this->redirectToRoute($route, [], Response::HTTP_SEE_OTHER);
    }
}
