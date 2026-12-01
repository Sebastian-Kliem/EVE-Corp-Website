<?php

namespace App\Service\Fitting;

use App\Entity\EveCharacter;
use App\Entity\Fitting\Fitting;
use App\Entity\User;
use App\Repository\FittingIngameCopyRepository;
use App\Repository\FittingRepository;
use App\Repository\FleetCompositionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Personal in-game fittings are only imported and shown with the user's consent (profile setting),
 * and never for characters the user excluded from the fitting library.
 */
class FittingSharingConsent
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FittingIngameCopyRepository $copyRepository,
        private readonly FittingRepository $fittingRepository,
        private readonly FleetCompositionRepository $fleetRepository,
    ) {}

    public function isGranted(?User $user): bool
    {
        return $user !== null && $user->isShareFittings();
    }

    /**
     * Whether the character shows up in the fitting library (pilots, filters, own characters).
     */
    public function isCharacterVisible(EveCharacter $character): bool
    {
        $user = $character->getUser();

        return $user !== null && !$user->isFittingCharacterExcluded((int) $character->getId());
    }

    /**
     * Whether the in-game fittings of the character may be imported or written.
     */
    public function isCharacterShared(EveCharacter $character): bool
    {
        return $this->isGranted($character->getUser()) && $this->isCharacterVisible($character);
    }

    /**
     * Removes in-game copies of characters that are not shared and the imported fits only they had.
     *
     * @return array{copies: int, fittings: int}
     */
    public function purgeAllUnshared(): array
    {
        $totals = ['copies' => 0, 'fittings' => 0];
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $user) {
            $result = $this->purgeUser($user);
            $totals['copies'] += $result['copies'];
            $totals['fittings'] += $result['fittings'];
        }

        return $totals;
    }

    /**
     * Purges all copies without consent, otherwise only those of excluded characters.
     * Fits in a fleet stay, they were chosen deliberately.
     *
     * @return array{copies: int, fittings: int}
     */
    public function purgeUser(User $user): array
    {
        $affectedFittings = [];
        $removedCopies = 0;
        foreach ($this->copyRepository->findByUser($user) as $copy) {
            if ($this->isCharacterShared($copy->getCharacter())) {
                continue;
            }
            $removedCopies++;
            $fitting = $copy->getFitting();
            $fitting->getIngameCopies()->removeElement($copy);
            $this->entityManager->remove($copy);
            $affectedFittings[(int) $fitting->getId()] = $fitting;
        }
        if (!$this->isGranted($user)) {
            foreach ($this->fittingRepository->findBy(['createdBy' => $user, 'imported' => true]) as $fitting) {
                $affectedFittings[(int) $fitting->getId()] = $fitting;
            }
        }

        $removedFittings = 0;
        foreach ($affectedFittings as $fitting) {
            $removedFittings += $this->_cleanUpFitting($fitting, $user) ? 1 : 0;
        }
        $this->entityManager->flush();

        return ['copies' => $removedCopies, 'fittings' => $removedFittings];
    }

    /**
     * @return bool true when the fitting was removed
     */
    private function _cleanUpFitting(Fitting $fitting, User $user): bool
    {
        if (!$fitting->isImported()) {
            return false;
        }

        $remainingCopy = $fitting->getIngameCopies()->first();
        if ($remainingCopy === false) {
            if (!empty($this->fleetRepository->findFleetNamesUsingFitting($fitting))) {
                return false;
            }
            $this->entityManager->remove($fitting);
            return true;
        }

        // Still shared by another user: credit the import to them
        if ($fitting->getCreatedBy()?->getId() === $user->getId()) {
            $fitting->setCreatedBy($remainingCopy->getCharacter()->getUser());
        }

        return false;
    }
}
