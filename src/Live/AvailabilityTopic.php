<?php

declare(strict_types=1);

namespace App\Live;

/** Sujet Mercure des places restantes d'un événement, partagé par l'émetteur et les pages. */
final class AvailabilityTopic
{
    public static function for(string $eventSlug): string
    {
        return 'guichet/places/'.$eventSlug;
    }
}
