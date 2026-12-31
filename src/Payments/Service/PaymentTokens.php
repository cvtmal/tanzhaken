<?php

declare(strict_types=1);

namespace App\Payments\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * The token of the public payment page (`/p/{token}`): the request id and a 128-bit MAC over it,
 * so nothing has to be stored and the teacher's list can show the link again at any time.
 */
final class PaymentTokens
{
    private const CONTEXT = 'payments.page.v1:';
    private const MAC_BYTES = 16;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    public function tokenFor(Uuid $requestId): string
    {
        return rtrim(strtr(base64_encode($requestId->toBinary().$this->mac($requestId->toBinary())), '+/', '-_'), '=');
    }

    /**
     * The request id of a genuine token; null for anything else.
     */
    public function requestId(string $token): ?Uuid
    {
        if (1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }
        $bytes = base64_decode(strtr($token, '-_', '+/'), true);
        if (false === $bytes || 16 + self::MAC_BYTES !== \strlen($bytes)) {
            return null;
        }
        $id = substr($bytes, 0, 16);

        return hash_equals($this->mac($id), substr($bytes, 16)) ? Uuid::fromBinary($id) : null;
    }

    private function mac(string $id): string
    {
        if ('' === $this->secret) {
            throw new \LogicException('APP_SECRET must be set: payment page links are signed with it.');
        }

        return substr(hash_hmac('sha256', self::CONTEXT.$id, $this->secret, true), 0, self::MAC_BYTES);
    }
}
