<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

/** Affiche les comptes de démonstration sur la page de connexion (désactivable en production). */
final class DemoExtension extends AbstractExtension implements GlobalsInterface
{
    public function __construct(
        #[Autowire('%env(bool:DEMO_ACCOUNTS)%')]
        private readonly bool $demoAccounts,
    ) {
    }

    public function getGlobals(): array
    {
        return ['demo_accounts' => $this->demoAccounts];
    }
}
