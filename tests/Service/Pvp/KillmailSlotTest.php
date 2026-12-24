<?php

namespace App\Tests\Service\Pvp;

use App\Service\Pvp\KillmailSlot;
use PHPUnit\Framework\TestCase;

class KillmailSlotTest extends TestCase
{
    public function testFlagsAreMappedToSlotGroups(): void
    {
        $this->assertSame(KillmailSlot::LOW, KillmailSlot::fromFlag(11));
        $this->assertSame(KillmailSlot::MID, KillmailSlot::fromFlag(26));
        $this->assertSame(KillmailSlot::HIGH, KillmailSlot::fromFlag(27));
        $this->assertSame(KillmailSlot::RIG, KillmailSlot::fromFlag(94));
        $this->assertSame(KillmailSlot::SUBSYSTEM, KillmailSlot::fromFlag(125));
        $this->assertSame(KillmailSlot::DRONE, KillmailSlot::fromFlag(87));
        $this->assertSame(KillmailSlot::FIGHTER, KillmailSlot::fromFlag(159));
        $this->assertSame(KillmailSlot::IMPLANT, KillmailSlot::fromFlag(89));
        $this->assertSame(KillmailSlot::CARGO, KillmailSlot::fromFlag(5));
        $this->assertSame(KillmailSlot::CARGO, KillmailSlot::fromFlag(134));
        $this->assertSame(KillmailSlot::OTHER, KillmailSlot::fromFlag(0));
    }
}
