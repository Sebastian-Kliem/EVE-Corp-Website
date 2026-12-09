<?php

namespace App\Tests\Service\StationFee;

use App\Entity\StationFee\StationFeeMember;
use App\Entity\StationFee\StationFeePause;
use App\Entity\StationFee\StationFeePayment;
use App\Entity\StationFee\StationFeeRate;
use App\Entity\User;
use App\Repository\StationFeeMemberRepository;
use App\Repository\StationFeeRateRepository;
use App\Repository\UserRepository;
use App\Service\StationFee\StationFeeManager;
use App\Service\StationFee\StationFeeValidationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

class StationFeeManagerTest extends TestCase
{
    private StationFeeRateRepository&Stub $rateRepository;
    private StationFeeManager $manager;

    protected function setUp(): void
    {
        $this->rateRepository = $this->createStub(StationFeeRateRepository::class);
        $this->manager = new StationFeeManager(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(StationFeeMemberRepository::class),
            $this->rateRepository,
            $this->createStub(UserRepository::class),
            new RoleHierarchy(['ROLE_MEMBER' => ['ROLE_RECRUIT'], 'ROLE_OFFICER' => ['ROLE_MEMBER'], 'ROLE_CEO' => ['ROLE_OFFICER']]),
        );
    }

    public function testRateChangeAppliesFromNextMonth(): void
    {
        $this->rateRepository->method('count')->willReturn(1);

        $rate = $this->manager->setRate(250, $this->_createUser('ROLE_CEO'), new \DateTimeImmutable('2026-12-09'));

        $this->assertSame('2027-01-01', $rate->getValidFrom()->format('Y-m-d'));
    }

    public function testFirstRateAppliesImmediately(): void
    {
        $this->rateRepository->method('count')->willReturn(0);

        $rate = $this->manager->setRate(200, $this->_createUser('ROLE_CEO'), new \DateTimeImmutable('2026-12-09'));

        $this->assertSame('2026-12-01', $rate->getValidFrom()->format('Y-m-d'));
    }

    public function testRepeatedRateChangeUpdatesPendingRate(): void
    {
        $pendingRate = new StationFeeRate(250, new \DateTimeImmutable('2027-01-01'));
        $this->rateRepository->method('count')->willReturn(2);
        $this->rateRepository->method('findOneByValidFrom')->willReturn($pendingRate);

        $rate = $this->manager->setRate(300, $this->_createUser('ROLE_CEO'), new \DateTimeImmutable('2026-12-09'));

        $this->assertSame($pendingRate, $rate);
        $this->assertSame(300, $rate->getAmount());
    }

    public function testOverlappingPauseIsRejected(): void
    {
        $member = $this->_createMember();
        $member->addPause(new StationFeePause($member, new \DateTimeImmutable('2026-04-01')));

        $this->expectException(StationFeeValidationException::class);

        $this->manager->addPause($member, new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-09-01'));
    }

    public function testPauseBeforeExistingPauseIsAccepted(): void
    {
        $member = $this->_createMember();
        $member->addPause(new StationFeePause($member, new \DateTimeImmutable('2026-04-01')));

        $pause = $this->manager->addPause($member, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-01'));

        $this->assertCount(2, $member->getPauses());
        $this->assertSame('2026-03-01', $pause->getEndMonth()?->format('Y-m-d'));
    }

    public function testPauseEndingBeforeStartIsRejected(): void
    {
        $this->expectException(StationFeeValidationException::class);

        $this->manager->addPause($this->_createMember(), new \DateTimeImmutable('2026-05-01'), new \DateTimeImmutable('2026-04-01'));
    }

    public function testMemberWithPaymentsCannotBeRemoved(): void
    {
        $member = $this->_createMember();
        new StationFeePayment($member, 200, new \DateTimeImmutable('2026-01-01'));

        $this->expectException(StationFeeValidationException::class);

        $this->manager->removeMember($member);
    }

    public function testRecruitCannotBecomeMember(): void
    {
        $this->expectException(StationFeeValidationException::class);

        $this->manager->addMember($this->_createUser('ROLE_RECRUIT'), new \DateTimeImmutable('2026-12-01'));
    }

    public function testZeroPaymentIsRejected(): void
    {
        $this->expectException(StationFeeValidationException::class);

        $this->manager->createPayment($this->_createMember(), 0, new \DateTimeImmutable('2026-12-01'), null, $this->_createUser('ROLE_CEO'));
    }

    private function _createMember(): StationFeeMember
    {
        return new StationFeeMember($this->_createUser('ROLE_MEMBER'), new \DateTimeImmutable('2026-01-01'));
    }

    private function _createUser(string $role): User
    {
        return (new User())->setUsername('pilot')->setRoles([$role]);
    }
}
