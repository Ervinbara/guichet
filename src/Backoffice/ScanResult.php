<?php

declare(strict_types=1);

namespace App\Backoffice;

/** Verdict du contrôle d'un billet à l'entrée. */
final readonly class ScanResult
{
    public const string VALID = 'valid';
    public const string ALREADY_SCANNED = 'already_scanned';
    public const string FORGED = 'forged';
    public const string UNKNOWN = 'unknown';
    public const string OTHER_EVENT = 'other_event';

    private function __construct(
        public string $status,
        public string $message,
        public ?string $category = null,
        public ?\DateTimeImmutable $scannedAt = null,
    ) {
    }

    public static function valid(string $category): self
    {
        return new self(self::VALID, 'Billet valide', $category);
    }

    public static function alreadyScanned(string $category, \DateTimeImmutable $at): self
    {
        return new self(self::ALREADY_SCANNED, 'Déjà utilisé', $category, $at);
    }

    public static function forged(): self
    {
        return new self(self::FORGED, 'Faux billet');
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN, 'Billet inconnu');
    }

    public static function otherEvent(): self
    {
        return new self(self::OTHER_EVENT, 'Billet d\'un autre événement');
    }

    public function isValid(): bool
    {
        return self::VALID === $this->status;
    }

    /** @return array{status: string, message: string, category: string|null, scannedAt: string|null} */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'message' => $this->message,
            'category' => $this->category,
            'scannedAt' => $this->scannedAt?->format(\DATE_ATOM),
        ];
    }
}
