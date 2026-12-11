<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Routing\Attribute\Route;

final class PageController extends AbstractController
{
    /** Page statique : identique pour tous, elle peut rester une heure en cache partagé. */
    #[Route('/comment-ca-marche', name: 'how_it_works', methods: ['GET'])]
    #[Cache(public: true, maxage: 300, smaxage: 3600)]
    public function howItWorks(): Response
    {
        return $this->render('page/how_it_works.html.twig', [
            'repository' => 'https://github.com/Ervinbara/guichet/blob/main/',
        ]);
    }
}
