<?php

declare(strict_types=1);

namespace App\WaitingRoom;

enum WaitingRoomState: string
{
    case Waiting = 'waiting';
    case Admitted = 'admitted';
    case SoldOut = 'sold_out';
    /** Visiteur inconnu : jamais entré, ou absent trop longtemps. */
    case Unknown = 'unknown';
}
