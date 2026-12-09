<?php

namespace App\Tests\Service\StationFee;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeePause;
use App\Entity\StationFee\StationFeePayment;
use App\Entity\StationFee\StationFeeRate;
use App\Entity\User;
use App\Service\StationFee\StationFeeCalculator;
use PHPUnit\Framework\TestCase;

class StationFeeCalculatorTest extends TestCase
{
    private StationFeeCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new StationFeeCalculator();
    }

    public function testMonthOfNormalizesToFirstDay(): void
    {
        $this->assertSame('2026-12-01 00:00:00', StationFeeCalculator::monthOf(new \DateTimeImmutable('2026-12-09 13:45'))->format('Y-m-d H:i:s'));
    }

    public function testRateChangeAppliesFromItsMonth(): void
    {
        $rates = [new StationFeeRate(200, $this->_month('2026-01')), new StationFeeRate(250, $this->_month('2027-01'))];

        $this->assertSame(0, $this->calculator->getRateForMonth($rates, $this->_month('2025-12')));
        $this->assertSame(200, $this->calculator->getRateForMonth($rates, $this->_month('2026-12')));
        $this->assertSame(250, $this->calculator->getRateForMonth($rates, $this->_month('2027-03')));
    }

    public function testBalanceCountsDueOnlyUntilCurrentMonth(): void
    {
        $member = $this->_createMember('2026-01');
        $this->_pay($member, 2200, '2026-08-15');

        $balance = $this->calculator->calculateBalance($member, $this->_rates(200), $this->_month('2026-12'));

        $this->assertSame(2200, $balance['paid']);
        $this->assertSame(2400, $balance['due']);
        $this->assertSame(-200, $balance['balance']);
        $this->assertSame('2026-11', $balance['paidUntil']?->format('Y-m'));
    }

    public function testPrepaymentCoversFutureMonths(): void
    {
        $member = $this->_createMember('2026-10');
        $this->_pay($member, 600, '2026-10-01');

        $balance = $this->calculator->calculateBalance($member, $this->_rates(200), $this->_month('2026-10'));

        $this->assertSame(400, $balance['balance']);
        $this->assertSame('2026-12', $balance['paidUntil']?->format('Y-m'));
    }

    public function testPausedMonthsAreNotDue(): void
    {
        $member = $this->_createMember('2026-01');
        $member->addPause(new StationFeePause($member, $this->_month('2026-04'), $this->_month('2026-06')));

        $this->assertSame(0, $this->calculator->getDueForMonth($member, $this->_rates(200), $this->_month('2026-05')));
        $this->assertSame(200, $this->calculator->getDueForMonth($member, $this->_rates(200), $this->_month('2026-07')));
        $this->assertSame(1800, $this->calculator->getDueTotal($member, $this->_rates(200), $this->_month('2026-12')));
    }

    public function testOpenPauseStopsAllFurtherFees(): void
    {
        $member = $this->_createMember('2026-01');
        $member->addPause(new StationFeePause($member, $this->_month('2026-04')));
        $this->_pay($member, 600, '2026-01-01');

        $balance = $this->calculator->calculateBalance($member, $this->_rates(200), $this->_month('2026-12'));

        $this->assertSame(0, $balance['balance']);
        $this->assertSame('2026-03', $balance['paidUntil']?->format('Y-m'));
        $this->assertTrue($this->calculator->isPausedInMonth($member, $this->_month('2030-01')));
    }

    public function testNoPaymentMeansNotCovered(): void
    {
        $member = $this->_createMember('2026-12');

        $balance = $this->calculator->calculateBalance($member, $this->_rates(200), $this->_month('2026-12'));

        $this->assertSame(-200, $balance['balance']);
        $this->assertNull($balance['paidUntil']);
    }

    public function testMonthsBeforeStartAreNotDue(): void
    {
        $member = $this->_createMember('2026-06');

        $this->assertSame(0, $this->calculator->getDueForMonth($member, $this->_rates(200), $this->_month('2026-05')));
        $this->assertSame(1400, $this->calculator->getDueTotal($member, $this->_rates(200), $this->_month('2026-12')));
    }

    /**
     * @return StationFeeRate[]
     */
    private function _rates(int $amount): array
    {
        return [new StationFeeRate($amount, $this->_month('2020-01'))];
    }

    private function _createMember(string $startMonth): StationFeeMember
    {
        return new StationFeeMember((new User())->setUsername('pilot'), $this->_month($startMonth));
    }

    private function _pay(StationFeeMember $member, int $amount, string $date): void
    {
        new StationFeePayment($member, $amount, new \DateTimeImmutable($date));
    }

    private function _month(string $month): \DateTimeImmutable
    {
        return new \DateTimeImmutable($month . '-01');
    }
}
