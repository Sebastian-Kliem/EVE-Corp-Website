<?php

namespace App\Tests\Service\Pi;

use App\Service\Pi\PiPinDesignator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PiPinDesignatorTest extends TestCase
{
    #[DataProvider('knownDesignatorProvider')]
    public function testMatchesInGameDesignator(int|string $pinId, string $expected): void
    {
        $this->assertSame($expected, PiPinDesignator::fromPinId($pinId));
    }

    // Pairs read from the in-game PI window
    public static function knownDesignatorProvider(): array
    {
        return [
            [1052733517245, '8K-93V'],
            [1055457802542, 'DQ-FOT'],
            [1055458477654, 'LQ-L7U'],
            [1052735406951, 'S9-CHW'],
            [1052735406964, '7A-CHW'],
            [1052624067531, 'YU-J6H'],
            [1055140706950, 'FL-NEU'],
            ['1052623955203', '8P-O3H'],
        ];
    }
}
