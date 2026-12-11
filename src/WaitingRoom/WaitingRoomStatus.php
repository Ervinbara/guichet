<?php

declare(strict_types=1);

namespace App\WaitingRoom;

final readonly class WaitingRoomStatus
{
    /** @param int $position rang dans la file (1 = prochain), 0 hors de la file */
    public function __construct(
        public WaitingRoomState $state,
        public int $position,
        public int $retryAfterSeconds,
    ) {
    }

    public function isAdmitted(): bool
    {
        return WaitingRoomState::Admitted === $this->state;
    }
}
