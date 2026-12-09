<?php

declare(strict_types=1);

namespace App\Ticketing\Exception;

use App\Entity\TicketCategory;

final class SoldOutException extends \RuntimeException
{
    public function __construct(public readonly TicketCategory $category, public readonly int $requested)
    {
        parent::__construct(\sprintf('Plus assez de places « %s » (demandées : %d).', $category->getName(), $requested));
    }
}
