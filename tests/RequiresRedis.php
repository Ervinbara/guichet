<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Component\DependencyInjection\ContainerInterface;

/** Ces tests exécutent le vrai script Lua : un Redis simulé ne prouverait rien. */
trait RequiresRedis
{
    protected static function flushWaitingRooms(ContainerInterface $container): void
    {
        $reason = null;
        if (!\extension_loaded('redis')) {
            $reason = 'extension redis absente';
        } else {
            try {
                $redis = $container->get('app.redis');
                self::assertInstanceOf(\Redis::class, $redis);
                $keys = $redis->keys('waiting_room:{concert-test}:*');
                if (\is_array($keys) && [] !== $keys) {
                    $redis->del($keys);
                }
            } catch (\RedisException|\Symfony\Component\Cache\Exception\InvalidArgumentException $e) {
                $reason = $e->getMessage();
            }
        }

        if (null !== $reason) {
            // En CI, un test sauté passerait inaperçu : on préfère un échec.
            false !== getenv('CI') ? self::fail('Redis requis : '.$reason) : self::markTestSkipped('Redis requis : '.$reason);
        }
    }
}
