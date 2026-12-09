<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ticketing\TicketSigner;
use PHPUnit\Framework\TestCase;

final class TicketSignerTest extends TestCase
{
    private const string KEY = 'a-test-signing-key-of-at-least-32-chars';
    private const string CODE = '0193b2c4-7e1a-7f3c-9d2e-1a2b3c4d5e6f';

    public function testSignedPayloadIsVerified(): void
    {
        $signer = new TicketSigner(self::KEY);

        self::assertSame(self::CODE, $signer->verify($signer->sign(self::CODE)));
    }

    public function testForgedOrTamperedPayloadIsRejected(): void
    {
        $signer = new TicketSigner(self::KEY);
        $payload = $signer->sign(self::CODE);

        self::assertNull($signer->verify(str_replace('0193', '0194', $payload)), 'code modifié');
        self::assertNull($signer->verify('GCH1.'.self::CODE.'.fausse-signature'), 'signature inventée');
        self::assertNull($signer->verify(self::CODE), 'code brut sans signature');
        self::assertNull((new TicketSigner(str_repeat('x', 32)))->verify($payload), 'autre clé');
    }

    public function testShortKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TicketSigner('trop-courte');
    }
}
