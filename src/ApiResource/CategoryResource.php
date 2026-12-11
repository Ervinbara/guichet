<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;

final readonly class CategoryResource
{
    public function __construct(
        public string $name,
        #[ApiProperty(description: 'Prix en centimes d\'euro')]
        public int $priceCents,
        #[ApiProperty(description: 'Places encore disponibles (à 2 s près)')]
        public int $available,
    ) {
    }
}
