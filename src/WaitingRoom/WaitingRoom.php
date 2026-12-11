<?php

declare(strict_types=1);

namespace App\WaitingRoom;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Salle d'attente virtuelle : au plus `capacity` acheteurs à la fois dans le tunnel d'achat.
 *
 * La base ne voit jamais la foule, seulement ce flux régulier. L'état vit dans Redis :
 *  - queue  : file d'attente, triée par numéro d'arrivée ;
 *  - seen   : dernière visite de chacun (un onglet fermé ne bloque pas la file) ;
 *  - active : acheteurs admis, avec la date de fin de leur créneau.
 *
 * Toute la décision tient dans un script Lua, que Redis exécute d'un bloc : deux visiteurs
 * ne peuvent pas prendre le même créneau, même avec plusieurs serveurs. Voir docs/adr/0005.
 */
final readonly class WaitingRoom
{
    public const int ADMISSION_TTL = 600;
    public const int PRESENCE_TTL = 30;
    private const int SOLD_OUT_TTL = 30;

    private const string SCRIPT = <<<'LUA'
        local queue, seen, active, sequence, soldout = KEYS[1], KEYS[2], KEYS[3], KEYS[4], KEYS[5]
        local now, visitor, capacity = tonumber(ARGV[1]), ARGV[2], tonumber(ARGV[3])
        local admission_ttl, presence_ttl, join = tonumber(ARGV[4]), tonumber(ARGV[5]), ARGV[6]

        redis.call('ZREMRANGEBYSCORE', active, '-inf', now)
        if redis.call('ZSCORE', active, visitor) then return {'admitted', 0} end

        -- Les absents quittent la file. Par lots, pour que le script reste très court.
        local gone = redis.call('ZRANGEBYSCORE', seen, '-inf', now - presence_ttl, 'LIMIT', 0, 200)
        if #gone > 0 then
            redis.call('ZREM', queue, unpack(gone))
            redis.call('ZREM', seen, unpack(gone))
        end

        if not redis.call('ZSCORE', queue, visitor) then
            if join ~= '1' then return {'unknown', 0} end
            redis.call('ZADD', queue, redis.call('INCR', sequence), visitor)
        end
        redis.call('ZADD', seen, now, visitor)
        for _, key in ipairs({queue, seen, sequence}) do redis.call('EXPIRE', key, 86400) end

        local rank = redis.call('ZRANK', queue, visitor)
        if redis.call('EXISTS', soldout) == 1 then return {'sold_out', rank + 1} end

        if rank < capacity - redis.call('ZCARD', active) then
            redis.call('ZREM', queue, visitor)
            redis.call('ZREM', seen, visitor)
            redis.call('ZADD', active, now + admission_ttl, visitor)
            redis.call('EXPIRE', active, admission_ttl)
            return {'admitted', 0}
        end

        return {'waiting', rank + 1}
        LUA;

    /** @param \Closure(): \Redis $redis connexion ouverte seulement si un événement utilise la salle d'attente */
    public function __construct(
        #[AutowireServiceClosure('app.redis')]
        private \Closure $redis,
        private ClockInterface $clock,
        #[Autowire('%env(int:WAITING_ROOM_CAPACITY)%')]
        private int $capacity,
    ) {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('WAITING_ROOM_CAPACITY doit valoir au moins 1.');
        }
    }

    /** Entre dans la file, ou retrouve sa place si on y est déjà. */
    public function enter(string $slug, string $visitorId): WaitingRoomStatus
    {
        return $this->run($slug, $visitorId, join: true);
    }

    /** Où en est ce visiteur ? Signale aussi qu'il est toujours là. */
    public function poll(string $slug, string $visitorId): WaitingRoomStatus
    {
        return $this->run($slug, $visitorId, join: false);
    }

    public function isAdmitted(string $slug, string $visitorId): bool
    {
        $expiresAt = ($this->redis)()->zScore($this->key($slug, 'active'), $visitorId);

        return is_numeric($expiresAt) && (float) $expiresAt > $this->clock->now()->getTimestamp();
    }

    /** Libère le créneau (commande passée, ou plus rien à acheter) : le suivant peut entrer. */
    public function leave(string $slug, string $visitorId): void
    {
        $redis = ($this->redis)();
        foreach (['active', 'queue', 'seen'] as $set) {
            $redis->zRem($this->key($slug, $set), $visitorId);
        }
    }

    /**
     * Plus de places : inutile de faire défiler toute la file devant une page « complet ».
     * Le signal s'efface seul, car des réservations non payées peuvent revenir en vente.
     */
    public function markSoldOut(string $slug): void
    {
        ($this->redis)()->setex($this->key($slug, 'soldout'), self::SOLD_OUT_TTL, '1');
    }

    private function run(string $slug, string $visitorId, bool $join): WaitingRoomStatus
    {
        $keys = array_map(fn (string $name): string => $this->key($slug, $name), ['queue', 'seen', 'active', 'sequence', 'soldout']);
        $arguments = [
            (string) $this->clock->now()->getTimestamp(), $visitorId, (string) $this->capacity,
            (string) self::ADMISSION_TTL, (string) self::PRESENCE_TTL, $join ? '1' : '0',
        ];

        $redis = ($this->redis)();
        $result = $redis->evalSha(sha1(self::SCRIPT), [...$keys, ...$arguments], \count($keys));
        if (false === $result) {
            // Premier appel depuis le démarrage de Redis : le script n'y est pas encore enregistré.
            $redis->clearLastError();
            $result = $redis->eval(self::SCRIPT, [...$keys, ...$arguments], \count($keys));
        }
        if (!\is_array($result) || !\is_string($result[0] ?? null) || !\is_int($result[1] ?? null)) {
            throw new \RuntimeException('Salle d\'attente indisponible : '.($redis->getLastError() ?? 'réponse Redis inattendue'));
        }

        // Plus on est loin, moins on interroge souvent : la charge reste bornée quand la file s'allonge.
        $retryAfter = min(10, 2 + intdiv($result[1], $this->capacity));

        return new WaitingRoomStatus(WaitingRoomState::from($result[0]), $result[1], $retryAfter);
    }

    private function key(string $slug, string $name): string
    {
        // Les accolades gardent toutes les clés d'un événement sur le même nœud d'un cluster Redis.
        return \sprintf('waiting_room:{%s}:%s', $slug, $name);
    }
}
