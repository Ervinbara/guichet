<?php

declare(strict_types=1);

namespace App\Ticketing;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signe le contenu des QR codes (HMAC-SHA256).
 *
 * Le contrôle à l'entrée peut ainsi rejeter un faux billet immédiatement, même sans
 * réseau : seul le serveur connaît la clé, un QR code fabriqué à la main est invalide.
 */
final readonly class TicketSigner
{
    private const string PREFIX = 'GCH1';

    public function __construct(
        #[Autowire('%env(TICKET_SIGNING_KEY)%')]
        private string $key,
    ) {
        if (\strlen($key) < 32) {
            throw new \InvalidArgumentException('TICKET_SIGNING_KEY doit faire au moins 32 caractères.');
        }
    }

    public function sign(string $ticketCode): string
    {
        return \sprintf('%s.%s.%s', self::PREFIX, $ticketCode, $this->signature($ticketCode));
    }

    /** @return string|null le code du billet si la signature est valide */
    public function verify(string $payload): ?string
    {
        $parts = explode('.', $payload);
        if (3 !== \count($parts) || self::PREFIX !== $parts[0]) {
            return null;
        }

        return hash_equals($this->signature($parts[1]), $parts[2]) ? $parts[1] : null;
    }

    private function signature(string $ticketCode): string
    {
        $mac = hash_hmac('sha256', self::PREFIX.'.'.$ticketCode, $this->key, true);

        // 128 bits suffisent et gardent un QR code compact, donc lisible rapidement.
        return rtrim(strtr(base64_encode(substr($mac, 0, 16)), '+/', '-_'), '=');
    }
}
