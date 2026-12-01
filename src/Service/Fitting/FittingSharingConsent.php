<?php

namespace App\Service\Fitting;

use App\Entity\Fitting\Fitting;
use App\Entity\User;
use App\Repository\FittingIngameCopyRepository;
use App\Repository\FittingRepository;
use App\Repository\FleetCompositionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Personal in-game fittings are only imported and shown with the user's consent (profile setting).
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
     * Removes the in-game copies of all users without consent and the imported fits only they had.
     *
     * @return array{copies: int, fittings: int}
     */
    public function purgeAllWithoutConsent(): array
    {
        $totals = ['copies' => 0, 'fittings' => 0];
        foreach ($this->entityManager->getRepository(User::class)->findBy(['shareFittings' => false]) as $user) {
            $result = $this->purgeUser($user);
            $totals['copies'] += $result['copies'];
            $totals['fittings'] += $result['fittings'];
        }

        return $totals;
    }

    /**
     * Fits in a fleet stay, they were chosen deliberately.
     *
     * @return array{copies: int, fittings: int}
     */
    public function purgeUser(User $user): array
    {
        $affectedFittings = [];
        $copies = $this->copyRepository->findByUser($user);
        foreach ($copies as $copy) {
            $fitting = $copy->getFitting();
            $fitting->getIngameCopies()->removeElement($copy);
            $this->entityManager->remove($copy);
            $affectedFittings[(int) $fitting->getId()] = $fitting;
        }
        foreach ($this->fittingRepository->findBy(['createdBy' => $user, 'imported' => true]) as $fitting) {
            $affectedFittings[(int) $fitting->getId()] = $fitting;
        }

        $removedFittings = 0;
        foreach ($affectedFittings as $fitting) {
            $removedFittings += $this->_cleanUpFitting($fitting, $user) ? 1 : 0;
        }
        $this->entityManager->flush();

        return ['copies' => count($copies), 'fittings' => $removedFittings];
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
