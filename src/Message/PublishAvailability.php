<?php

declare(strict_types=1);

namespace App\Message;

/** Diffuser en direct les places restantes d'un événement aux pages ouvertes. */
final readonly class PublishAvailability
{
    public function __construct(public int $eventId)
    {
    }
}
