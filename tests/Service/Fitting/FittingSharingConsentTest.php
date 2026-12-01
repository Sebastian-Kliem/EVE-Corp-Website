<?php

namespace App\Tests\Service\Fitting;

use App\Entity\EveCharacter;
use App\Entity\Fitting\Fitting;
use App\Entity\Fitting\FittingIngameCopy;
use App\Entity\User;
use App\Repository\FittingIngameCopyRepository;
use App\Repository\FittingRepository;
use App\Repository\FleetCompositionRepository;
use App\Service\Fitting\FittingSharingConsent;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class FittingSharingConsentTest extends TestCase
{
    public function testPurgeRemovesCopiesAndImportedFitsOnlyThePurgedUserHad(): void
    {
        $revokingUser = $this->_createUser(1);
        $sharingUser = $this->_createUser(2);
        $revokingCharacter = $this->_createCharacter(10, $revokingUser);
        $sharingCharacter = $this->_createCharacter(20, $sharingUser);

        $onlyOwnFit = $this->_createFitting(100, true, $revokingUser);
        $sharedFit = $this->_createFitting(101, true, $revokingUser);
        $websiteFit = $this->_createFitting(102, false, $revokingUser);
        $fleetFit = $this->_createFitting(103, true, $revokingUser);

        $ownCopies = [
            $this->_addCopy($onlyOwnFit, $revokingCharacter),
            $this->_addCopy($sharedFit, $revokingCharacter),
            $this->_addCopy($websiteFit, $revokingCharacter),
            $this->_addCopy($fleetFit, $revokingCharacter),
        ];
        $remainingCopy = $this->_addCopy($sharedFit, $sharingCharacter);

        $removed = [];
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('remove')->willReturnCallback(static function (object $entity) use (&$removed): void {
            $removed[] = $entity;
        });

        $copyRepository = $this->createStub(FittingIngameCopyRepository::class);
        $copyRepository->method('findByUser')->willReturn($ownCopies);
        $fittingRepository = $this->createStub(FittingRepository::class);
        $fittingRepository->method('findBy')->willReturn([$onlyOwnFit, $sharedFit, $fleetFit]);
        $fleetRepository = $this->createStub(FleetCompositionRepository::class);
        $fleetRepository->method('findFleetNamesUsingFitting')->willReturnCallback(
            static fn (Fitting $fitting): array => $fitting === $fleetFit ? ['Doktrin'] : []
        );

        $result = (new FittingSharingConsent($entityManager, $copyRepository, $fittingRepository, $fleetRepository))->purgeUser($revokingUser);

        $this->assertSame(['copies' => 4, 'fittings' => 1], $result);
        $this->assertContains($onlyOwnFit, $removed);
        $this->assertNotContains($sharedFit, $removed);
        $this->assertNotContains($websiteFit, $removed);
        $this->assertNotContains($fleetFit, $removed);
        $this->assertSame([$remainingCopy], array_values($sharedFit->getIngameCopies()->toArray()));
        $this->assertSame($sharingUser, $sharedFit->getCreatedBy());
        $this->assertSame($revokingUser, $websiteFit->getCreatedBy());
    }

    public function testPurgeOnlyRemovesCopiesOfExcludedCharactersWhenConsentIsGiven(): void
    {
        $user = $this->_createUser(1);
        $user->setShareFittings(true);
        $user->setFittingExcludedCharacterIds([11]);
        $mainCharacter = $this->_createCharacter(10, $user);
        $researchAlt = $this->_createCharacter(11, $user);

        $mainFit = $this->_createFitting(200, true, $user);
        $altFit = $this->_createFitting(201, true, $user);
        $mainCopy = $this->_addCopy($mainFit, $mainCharacter);
        $altCopy = $this->_addCopy($altFit, $researchAlt);

        $removed = [];
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('remove')->willReturnCallback(static function (object $entity) use (&$removed): void {
            $removed[] = $entity;
        });
        $copyRepository = $this->createStub(FittingIngameCopyRepository::class);
        $copyRepository->method('findByUser')->willReturn([$mainCopy, $altCopy]);
        $fleetRepository = $this->createStub(FleetCompositionRepository::class);
        $fleetRepository->method('findFleetNamesUsingFitting')->willReturn([]);

        $consent = new FittingSharingConsent($entityManager, $copyRepository, $this->createStub(FittingRepository::class), $fleetRepository);
        $result = $consent->purgeUser($user);

        $this->assertSame(['copies' => 1, 'fittings' => 1], $result);
        $this->assertSame([$altCopy, $altFit], $removed);
        $this->assertTrue($consent->isCharacterShared($mainCharacter));
        $this->assertFalse($consent->isCharacterVisible($researchAlt));
    }

    private function _createUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function _createCharacter(int $id, User $user): EveCharacter
    {
        return (new EveCharacter())->setId($id)->setUser($user);
    }

    private function _createFitting(int $id, bool $imported, User $creator): Fitting
    {
        $fitting = new Fitting();
        $fitting->setContent(587, [], 'hash' . $id);
        $fitting->setImported($imported);
        $fitting->setCreatedBy($creator);
        (new \ReflectionProperty(Fitting::class, 'id'))->setValue($fitting, $id);

        return $fitting;
    }

    private function _addCopy(Fitting $fitting, EveCharacter $character): FittingIngameCopy
    {
        $copy = new FittingIngameCopy($fitting, $character, random_int(1, PHP_INT_MAX));
        $fitting->getIngameCopies()->add($copy);

        return $copy;
    }
}
