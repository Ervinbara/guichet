<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\EventResource;
use App\Entity\Event;
use App\Repository\EventRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** @implements ProviderInterface<EventResource> */
final readonly class EventProvider implements ProviderInterface
{
    public function __construct(
        private EventRepository $events,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /** @return list<EventResource>|EventResource|null */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|EventResource|null
    {
        if ($operation instanceof CollectionOperationInterface) {
            return array_map($this->toResource(...), $this->events->findUpcoming($this->clock->now()));
        }

        $slug = $uriVariables['slug'] ?? null;
        $event = \is_string($slug) ? $this->events->findOneWithCategories($slug) : null;

        return null !== $event ? $this->toResource($event) : null;
    }

    private function toResource(Event $event): EventResource
    {
        return EventResource::fromEvent($event, $this->urls->generate('event_show', ['slug' => $event->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL));
    }
}
