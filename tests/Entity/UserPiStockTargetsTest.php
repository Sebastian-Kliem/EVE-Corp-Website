<?php

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\TestCase;

class UserPiStockTargetsTest extends TestCase
{
    public function testEveryTierDefaultsToNoBounds(): void
    {
        $targets = (new User())->getPiStockTargets();

        $this->assertSame([0, 1, 2, 3, 4], array_keys($targets));
        $this->assertSame(['min' => 0, 'max' => 0], $targets[3]);
    }

    public function testTargetsAreNormalized(): void
    {
        $user = (new User())->setPiStockTargets([
            1 => ['min' => '50000', 'max' => 200000],
            2 => ['min' => -5],
            7 => ['min' => 10],
            'junk' => 'value',
        ]);

        $targets = $user->getPiStockTargets();
        $this->assertSame(['min' => 50000, 'max' => 200000], $targets[1]);
        $this->assertSame(['min' => 0, 'max' => 0], $targets[2]);
        $this->assertArrayNotHasKey(7, $targets);
    }
}
