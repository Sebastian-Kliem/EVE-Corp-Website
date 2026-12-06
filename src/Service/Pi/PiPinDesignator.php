<?php

namespace App\Service\Pi;

/**
 * Short in-game designator of a PI structure (e.g. "8K-93V" for launchpad 1052733517245).
 * The client writes the pin ID in base 34, least significant digit first, with digit d shown as ALPHABET[d + 1].
 */
final class PiPinDesignator
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const BASE = 34;
    private const DIGIT_COUNT = 5;

    public static function fromPinId(int|string $pinId): string
    {
        $remaining = (int)$pinId;
        $characters = '';
        for ($position = 0; $position < self::DIGIT_COUNT; $position++) {
            $characters .= self::ALPHABET[$remaining % self::BASE + 1];
            $remaining = intdiv($remaining, self::BASE);
        }

        return substr($characters, 0, 2) . '-' . substr($characters, 2);
    }
}
