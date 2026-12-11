<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** Sonde de vie pour Docker et le répartiteur de charge : volontairement sans base ni Redis. */
#[AsController]
final readonly class HealthController
{
    #[Route('/sante', name: 'health', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response('ok', headers: ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }
}
