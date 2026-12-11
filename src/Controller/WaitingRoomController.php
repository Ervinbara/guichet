<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\EventRepository;
use App\WaitingRoom\WaitingRoom;
use App\WaitingRoom\WaitingRoomState;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/evenements/{slug}/file-attente')]
final class WaitingRoomController extends AbstractController
{
    private const string COOKIE = 'guichet_file';

    public function __construct(private readonly WaitingRoom $waitingRoom)
    {
    }

    #[Route('', name: 'waiting_room', methods: ['GET'])]
    public function enter(
        string $slug,
        Request $request,
        EventRepository $events,
        #[Autowire(service: 'limiter.queue_join_ip')] RateLimiterFactoryInterface $joinLimiter,
    ): Response {
        $event = $events->findOneBy(['slug' => $slug]) ?? throw $this->createNotFoundException();
        if (!$event->isWaitingRoomEnabled()) {
            return $this->redirectToRoute('event_book', ['slug' => $slug]);
        }

        $visitorId = self::visitorId($request);
        if (null === $visitorId) {
            // Seuls les nouveaux arrivants sont comptés : recharger la page ne pénalise personne.
            $limit = $joinLimiter->create($request->getClientIp())->consume();
            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            }
            $visitorId = bin2hex(random_bytes(16));
        }

        $status = $this->waitingRoom->enter($slug, $visitorId);
        $response = $status->isAdmitted()
            ? $this->redirectToRoute('event_book', ['slug' => $slug])
            : $this->render('waiting_room/show.html.twig', ['event' => $event, 'status' => $status]);

        $response->headers->setCookie(Cookie::create(self::COOKIE, $visitorId)
            ->withPath('/evenements/')
            ->withSecure($request->isSecure())
            ->withHttpOnly()
            ->withSameSite(Cookie::SAMESITE_LAX));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** Appelée en boucle par toute la file : Redis uniquement, jamais la base. */
    #[Route('/etat', name: 'waiting_room_status', methods: ['GET'])]
    public function status(string $slug, Request $request): JsonResponse
    {
        $visitorId = self::visitorId($request);
        $status = null === $visitorId ? null : $this->waitingRoom->poll($slug, $visitorId);

        return new JsonResponse([
            'state' => ($status->state ?? WaitingRoomState::Unknown)->value,
            'position' => $status->position ?? 0,
            'retry_after' => $status->retryAfterSeconds ?? 0,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public static function visitorId(Request $request): ?string
    {
        $id = $request->cookies->getString(self::COOKIE);

        return 1 === preg_match('/^[a-f0-9]{32}$/D', $id) ? $id : null;
    }
}
