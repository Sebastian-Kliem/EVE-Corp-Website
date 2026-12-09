<?php

namespace App\Command;

use App\Entity\StationFee\StationFeePayment;
use App\Entity\User;
use App\Repository\EveCharacterRepository;
use App\Repository\StationFeePaymentRepository;
use App\Repository\UserRepository;
use App\Service\StationFee\StationFeeImporter;
use App\Service\StationFee\StationFeeManager;
use App\Service\StationFee\StationFeeSpreadsheetReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:station-fee:import',
    description: 'One-time import of the station fee payments from the former spreadsheet (xlsx).',
)]
class StationFeeImportCommand extends Command
{
    private const SKIP_CHOICE = '(überspringen)';

    public function __construct(
        private readonly StationFeeSpreadsheetReader $reader,
        private readonly StationFeeImporter $importer,
        private readonly StationFeeManager $manager,
        private readonly StationFeePaymentRepository $paymentRepository,
        private readonly UserRepository $userRepository,
        private readonly EveCharacterRepository $characterRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the xlsx file')
            ->addOption('year', null, InputOption::VALUE_REQUIRED, 'Year of the payment table', (new \DateTimeImmutable())->format('Y'))
            ->addOption('sheet', null, InputOption::VALUE_REQUIRED, 'Name of the sheet with the payment table', 'Betrieb')
            ->addOption('map', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Assign a spreadsheet name to a user: "Name=username"')
            ->addOption('skip', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Spreadsheet name to leave out (e.g. not registered)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be imported');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        if (!$dryRun && $this->paymentRepository->existsWithSource(StationFeePayment::SOURCE_IMPORT)) {
            $io->error('Es wurden bereits Zahlungen importiert. Der Import läuft nur einmal.');

            return Command::FAILURE;
        }

        try {
            $spreadsheet = $this->reader->read((string) $input->getArgument('file'), (int) $input->getOption('year'), (string) $input->getOption('sheet'));
            $spreadsheet['members'] = $this->_withoutSkipped($spreadsheet['members'], $input->getOption('skip'));
            $usersByName = $this->_resolveUsers($spreadsheet['members'], $this->_parseMapOption($input->getOption('map')), $io, $input->isInteractive());
            $report = $this->importer->import($spreadsheet, $usersByName, !$dryRun);
        } catch (\RuntimeException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $this->_printReport($io, $report);

        if ($dryRun) {
            $io->note('Testlauf: es wurde nichts gespeichert.');
        } else {
            $io->success('Import abgeschlossen.');
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<array{name: string, inactive: bool, payments: array<string, int>}> $members
     * @param string[] $skippedNames
     *
     * @return list<array{name: string, inactive: bool, payments: array<string, int>}>
     */
    private function _withoutSkipped(array $members, array $skippedNames): array
    {
        $remaining = [];
        foreach ($members as $member) {
            if (!in_array($member['name'], $skippedNames, true)) {
                $remaining[] = $member;
            }
        }

        return $remaining;
    }

    /**
     * @param list<array{name: string, inactive: bool, payments: array<string, int>}> $members
     * @param array<string, string> $explicitMapping spreadsheet name => username
     * @param bool $interactive asks for unmatched names instead of failing
     *
     * @return array<string, User>
     */
    private function _resolveUsers(array $members, array $explicitMapping, SymfonyStyle $io, bool $interactive): array
    {
        $usersByName = [];
        $unresolved = [];
        foreach ($members as $member) {
            $name = $member['name'];
            $user = isset($explicitMapping[$name])
                ? $this->_findUserByUsername($explicitMapping[$name])
                : $this->_guessUser($name);

            if ($user === null && $interactive) {
                $user = $this->_askForUser($name, $io);
                if ($user === null) {
                    continue;
                }
            }
            if ($user === null) {
                $unresolved[] = $name;
                continue;
            }
            if (!$this->manager->isUnlockedMember($user)) {
                throw new \RuntimeException(sprintf('Benutzer "%s" (für "%s") ist nicht als Member freigeschaltet.', $user->getDisplayName(), $name));
            }
            if (in_array($user, $usersByName, true)) {
                throw new \RuntimeException(sprintf('Benutzer "%s" ist mehreren Namen der Tabelle zugeordnet.', $user->getDisplayName()));
            }
            $usersByName[$name] = $user;
        }

        if ($unresolved !== []) {
            throw new \RuntimeException(sprintf('Kein Benutzer gefunden für: %s. Bitte mit --map="Name=username" zuordnen.', implode(', ', $unresolved)));
        }

        return $usersByName;
    }

    /**
     * Matches the spreadsheet name against usernames and character names.
     */
    private function _guessUser(string $name): ?User
    {
        $user = $this->userRepository->findOneBy(['username' => $name]);
        if ($user !== null) {
            return $user;
        }

        return $this->characterRepository->findOneBy(['name' => $name])?->getUser();
    }

    private function _findUserByUsername(string $username): User
    {
        $user = $this->userRepository->findOneBy(['username' => $username]);
        if ($user === null) {
            throw new \RuntimeException(sprintf('Benutzer "%s" nicht gefunden.', $username));
        }

        return $user;
    }

    private function _askForUser(string $name, SymfonyStyle $io): ?User
    {
        $choices = [self::SKIP_CHOICE];
        foreach ($this->userRepository->findBy([], ['username' => 'ASC']) as $user) {
            $choices[] = (string) $user->getUsername();
        }

        $answer = $io->choice(sprintf('Welcher Benutzer gehört zu "%s"?', $name), $choices, self::SKIP_CHOICE);

        return $answer === self::SKIP_CHOICE ? null : $this->_findUserByUsername($answer);
    }

    /**
     * @param string[] $mapOptions
     *
     * @return array<string, string>
     */
    private function _parseMapOption(array $mapOptions): array
    {
        $mapping = [];
        foreach ($mapOptions as $mapOption) {
            $parts = explode('=', $mapOption, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                throw new \RuntimeException(sprintf('Ungültige Zuordnung "%s", erwartet "Name=username".', $mapOption));
            }
            $mapping[trim($parts[0])] = trim($parts[1]);
        }

        return $mapping;
    }

    /**
     * @param list<array{name: string, user: ?string, payments: int, total: int, pauseFrom: ?string}> $report
     */
    private function _printReport(SymfonyStyle $io, array $report): void
    {
        $tableRows = [];
        foreach ($report as $row) {
            $tableRows[] = [
                $row['name'],
                $row['user'] ?? '(übersprungen)',
                $row['payments'],
                number_format($row['total'], 0, ',', '.'),
                $row['pauseFrom'] !== null ? 'ab ' . $row['pauseFrom'] : '-',
            ];
        }

        $io->table(['Tabelle', 'Benutzer', 'Zahlungen', 'Summe ISK', 'Pause'], $tableRows);
    }
}
