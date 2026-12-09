<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class MoneyExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('price', $this->formatPrice(...))];
    }

    public function formatPrice(int $cents): string
    {
        // Espace insécable fine avant le symbole, comme le veut la typographie française.
        return number_format($cents / 100, 2, ',', "\u{202F}")."\u{00A0}€";
    }
}
