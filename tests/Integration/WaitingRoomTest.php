<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\RequiresRedis;
use App\WaitingRoom\WaitingRoom;
use App\WaitingRoom\WaitingRoomState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/** Capacité fixée à 2 acheteurs simultanés dans phpunit.dist.xml. */
final class WaitingRoomTest extends KernelTestCase
{
    use RequiresRedis;

    private const string EVENT = 'concert-test';

    private WaitingRoom $room;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        self::flushWaitingRooms(self::getContainer());
        $this->room = self::getContainer()->get(WaitingRoom::class);
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
    }

    public function testOnlyTheCapacityIsAdmittedAndOthersQueueInOrder(): void
    {
        $this->assertStatus(WaitingRoomState::Admitted, 0, 'a');
        $this->assertStatus(WaitingRoomState::Admitted, 0, 'b');
        $this->assertStatus(WaitingRoomState::Waiting, 1, 'c');
        $this->assertStatus(WaitingRoomState::Waiting, 2, 'd');
        $this->assertStatus(WaitingRoomState::Waiting, 1, 'c', 'recharger la page ne change pas le rang');
        self::assertTrue($this->room->isAdmitted(self::EVENT, 'a'));
        self::assertFalse($this->room->isAdmitted(self::EVENT, 'c'));
    }

    public function testLeavingLetsTheNextVisitorInWithoutQueueJumping(): void
    {
        $this->enterAll('a', 'b', 'c', 'd');
        $this->room->leave(self::EVENT, 'a');

        $this->assertPoll(WaitingRoomState::Waiting, 2, 'd', 'le 2e ne double pas le 1er, même s\'il interroge avant');
        $this->assertPoll(WaitingRoomState::Admitted, 0, 'c');
        $this->assertPoll(WaitingRoomState::Waiting, 1, 'd');
    }

    public function testAnAdmissionSlotExpires(): void
    {
        $this->enterAll('a', 'b');
        $this->clock->sleep(WaitingRoom::ADMISSION_TTL - 1);
        self::assertTrue($this->room->isAdmitted(self::EVENT, 'a'));
        $this->assertStatus(WaitingRoomState::Waiting, 1, 'c');

        $this->clock->sleep(1);
        self::assertFalse($this->room->isAdmitted(self::EVENT, 'a'));
        $this->assertPoll(WaitingRoomState::Admitted, 0, 'c');
    }

    public function testAbsentVisitorsLoseTheirPlace(): void
    {
        $this->enterAll('a', 'b', 'parti', 'present');
        $this->clock->sleep(20);
        $this->assertPoll(WaitingRoomState::Waiting, 2, 'present');
        $this->clock->sleep(10);

        $this->assertPoll(WaitingRoomState::Waiting, 1, 'present');
        $this->assertPoll(WaitingRoomState::Unknown, 0, 'parti');
    }

    public function testSoldOutStopsAdmissionsUntilTheSignalFades(): void
    {
        $this->enterAll('a', 'b', 'c');
        $this->room->leave(self::EVENT, 'a');
        $this->room->markSoldOut(self::EVENT);

        $this->assertPoll(WaitingRoomState::SoldOut, 1, 'c', 'le rang est conservé');
    }

    public function testUnknownVisitorCannotPollHisWayIn(): void
    {
        $this->assertPoll(WaitingRoomState::Unknown, 0, 'inconnu');
    }

    private function enterAll(string ...$visitors): void
    {
        foreach ($visitors as $visitor) {
            $this->room->enter(self::EVENT, $visitor);
        }
    }

    private function assertStatus(WaitingRoomState $state, int $position, string $visitor, string $message = ''): void
    {
        $status = $this->room->enter(self::EVENT, $visitor);
        self::assertSame([$state, $position], [$status->state, $status->position], $message);
    }

    private function assertPoll(WaitingRoomState $state, int $position, string $visitor, string $message = ''): void
    {
        $status = $this->room->poll(self::EVENT, $visitor);
        self::assertSame([$state, $position], [$status->state, $status->position], $message);
    }
}
