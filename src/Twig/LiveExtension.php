<?php

declare(strict_types=1);

namespace App\Twig;

use App\Live\AvailabilityTopic;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class LiveExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('availability_topic', AvailabilityTopic::for(...))];
    }
}
