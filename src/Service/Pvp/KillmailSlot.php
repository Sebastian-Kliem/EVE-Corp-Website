<?php

namespace App\Service\Pvp;

/**
 * Maps ESI inventory flags of killmail items to fitting slot groups.
 */
final class KillmailSlot
{
    public const HIGH = 'high';
    public const MID = 'mid';
    public const LOW = 'low';
    public const RIG = 'rig';
    public const SUBSYSTEM = 'subsystem';
    public const DRONE = 'drone';
    public const FIGHTER = 'fighter';
    public const IMPLANT = 'implant';
    public const CARGO = 'cargo';
    public const OTHER = 'other';

    private const FLAG_CARGO = 5;
    private const FLAG_DRONE_BAY = 87;
    private const FLAG_IMPLANT = 89;
    private const FLAG_SHIP_HANGAR = 90;
    private const FLAG_FLEET_HANGAR = 155;
    private const FLAG_FIGHTER_BAY = 158;

    public static function fromFlag(int $flag): string
    {
        return match (true) {
            $flag >= 11 && $flag <= 18 => self::LOW,
            $flag >= 19 && $flag <= 26 => self::MID,
            $flag >= 27 && $flag <= 34 => self::HIGH,
            $flag >= 92 && $flag <= 99 => self::RIG,
            $flag >= 125 && $flag <= 132 => self::SUBSYSTEM,
            $flag === self::FLAG_DRONE_BAY => self::DRONE,
            $flag === self::FLAG_FIGHTER_BAY, $flag >= 159 && $flag <= 163 => self::FIGHTER,
            $flag === self::FLAG_IMPLANT => self::IMPLANT,
            // Specialized holds (fuel, ore, gas, ...) count as cargo
            $flag === self::FLAG_CARGO, $flag === self::FLAG_SHIP_HANGAR, $flag === self::FLAG_FLEET_HANGAR, $flag >= 133 && $flag <= 154 => self::CARGO,
            default => self::OTHER,
        };
    }
}
