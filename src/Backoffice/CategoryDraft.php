<?php

declare(strict_types=1);

namespace App\Backoffice;

use App\Entity\TicketCategory;
use Symfony\Component\Validator\Constraints as Assert;

final class CategoryDraft
{
    /** Catégorie existante, ou null pour une nouvelle. */
    public ?int $id = null;

    #[Assert\NotBlank(message: 'Nommez la catégorie.')]
    #[Assert\Length(max: 80)]
    public string $name = '';

    #[Assert\NotNull(message: 'Indiquez le prix.')]
    #[Assert\PositiveOrZero(message: 'Le prix ne peut pas être négatif.')]
    #[Assert\LessThanOrEqual(1_000_000, message: 'Prix trop élevé.')]
    public ?int $priceCents = null;

    #[Assert\NotNull(message: 'Indiquez le nombre de places.')]
    #[Assert\PositiveOrZero(message: 'Le nombre de places ne peut pas être négatif.')]
    #[Assert\LessThanOrEqual(200_000, message: 'Au plus 200 000 places par catégorie.')]
    public ?int $quota = null;

    public static function fromCategory(TicketCategory $category): self
    {
        $draft = new self();
        $draft->id = $category->getId();
        $draft->name = $category->getName();
        $draft->priceCents = $category->getPriceCents();
        $draft->quota = $category->getQuota();

        return $draft;
    }
}
