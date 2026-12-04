<?php

namespace App\Controller\Wallet;

use App\Entity\EveCharacter;
use App\Entity\EveCharacterWalletJournalEntry;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Personal wallet journal over all characters of the user.
 */
#[IsGranted('ROLE_MEMBER')]
class WalletJournalController extends AbstractController
{
    private const MAX_ENTRIES = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {}

    #[Route('/wallet/journal', name: 'app_dashboard_wallet_journal', methods: ['GET'])]
    public function index(): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        $characters = $this->entityManager->getRepository(EveCharacter::class)->findBy([
            'user' => $currentUser
        ]);

        return $this->render('wallet/wallet_journal.html.twig', [
            'journalEntriesData' => $this->_buildJournalEntriesData($characters),
            'charactersData' => $this->_buildCharactersData($characters),
        ]);
    }

    /**
     * @param EveCharacter[] $characters
     */
    private function _buildJournalEntriesData(array $characters): array
    {
        if (empty($characters)) {
            return [];
        }

        $journalEntries = $this->entityManager->getRepository(EveCharacterWalletJournalEntry::class)->createQueryBuilder('j')
            ->where('j.character IN (:characters)')
            ->setParameter('characters', $characters)
            ->orderBy('j.date', \SortDirection::Descending)
            ->setMaxResults(self::MAX_ENTRIES)
            ->getQuery()
            ->getResult();

        $journalEntriesData = [];
        foreach ($journalEntries as $entry) {
            $journalEntriesData[] = [
                'characterId' => $entry->getCharacter()->getId(),
                'characterName' => $entry->getCharacter()->getName(),
                'refId' => $entry->getRefId(),
                'date' => $entry->getDate()->format('d.m.Y H:i:s'),
                'refType' => $entry->getRefType(),
                'amount' => (float)$entry->getAmount(),
                'balance' => (float)$entry->getBalance(),
                'description' => $entry->getDescription(),
                'reason' => $entry->getReason(),
            ];
        }

        return $journalEntriesData;
    }

    /**
     * @param EveCharacter[] $characters
     */
    private function _buildCharactersData(array $characters): array
    {
        $charactersData = [];
        foreach ($characters as $character) {
            $charactersData[] = [
                'id' => $character->getId(),
                'name' => $character->getName(),
                'tags' => $character->getTags(),
            ];
        }

        return $charactersData;
    }
}
