<?php

declare(strict_types=1);

namespace App\Payments\Controller;

use App\Payments\Service\Code\Iban;
use App\Payments\Service\Code\PaymentCodeImage;
use App\Payments\Service\PassOffer;
use App\Payments\Service\PassRenewals;
use App\Payments\Service\PaymentThrottle;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a student pays the next pass, also days later from a saved link. The path token is the
 * capability: no session, no cookie, nothing but the student's public label. A token that is not
 * genuine, renewals switched off and an account the code cannot be drawn for all give the same 404.
 */
final class PublicPaymentController extends AbstractController
{
    public function __construct(
        private readonly PassRenewals $renewals,
        private readonly PaymentCodeImage $image,
        private readonly PaymentThrottle $throttle,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/p/{token}', name: 'payments_public', methods: ['GET'])]
    public function show(Request $request, string $token): Response
    {
        $throttled = $this->throttled($request);
        if (null !== $throttled) {
            return $throttled;
        }
        $offer = $this->offer($token);
        if (null === $offer) {
            return $this->message('unavailable', Response::HTTP_NOT_FOUND);
        }
        if (null === $offer->code) {
            return $this->publicResponse($this->render('payments/public/paid.html.twig', ['offer' => $offer]));
        }

        return $this->publicResponse($this->render('payments/public/show.html.twig', [
            'offer' => $offer,
            'code_svg' => $this->image->svg($offer->code),
            'iban' => Iban::format($offer->code->iban),
        ]));
    }

    /**
     * The code as a picture for the photos of the phone that has to scan it. `inline`, so a browser
     * without downloads (the one inside a scanner app) shows it and a long press saves it.
     */
    #[Route('/p/{token}/code.png', name: 'payments_public_png', methods: ['GET'])]
    public function picture(Request $request, string $token): Response
    {
        $throttled = $this->throttled($request);
        if (null !== $throttled) {
            return $throttled;
        }
        $offer = $this->offer($token);
        if (null === $offer?->code) {
            return $this->message('unavailable', Response::HTTP_NOT_FOUND);
        }

        return $this->publicResponse(new Response($this->image->png($offer->code), headers: [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="payment-code.png"',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    private function offer(string $token): ?PassOffer
    {
        try {
            return $this->renewals->byToken($token);
        } catch (\InvalidArgumentException $e) {
            // The teacher's account cannot receive this payment, for example CHF to a euro account.
            $this->logger->error('A payment page has no code to show.', ['exception' => $e]);

            return null;
        }
    }

    private function throttled(Request $request): ?Response
    {
        $retryAt = $this->throttle->allowIp($request->getClientIp() ?? 'unknown');
        if (null === $retryAt) {
            return null;
        }
        $response = $this->message('too_many', Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) max(1, $retryAt->getTimestamp() - $this->clock->now()->getTimestamp()));

        return $response;
    }

    /**
     * @param 'unavailable'|'too_many' $kind
     */
    private function message(string $kind, int $status): Response
    {
        return $this->publicResponse($this->render('payments/public/message.html.twig', ['kind' => $kind], new Response(status: $status)));
    }

    private function publicResponse(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
