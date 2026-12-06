<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_USERNAME', fields: ['username'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    // Character whose skills are used for trading fees and taxes
    public const SETTING_TRADING_CHARACTER_ID = 'trading_character_id';
    public const SETTING_TRADING_ROUTE_MODE = 'trading_route_mode';
    public const TRADING_ROUTE_SHORTEST = 'shortest';
    // High security systems only
    public const TRADING_ROUTE_SECURE = 'secure';
    // Market group and item filter of the station trading list
    public const SETTING_TRADING_STATION_FILTER = 'trading_station_filter';
    public const SETTING_FITTING_EXCLUDED_CHARACTER_IDS = 'fitting_excluded_character_ids';
    // Wanted stock range per PI tier: [tier => ['min' => int, 'max' => int]], 0 disables a bound
    public const SETTING_PI_STOCK_TARGETS = 'pi_stock_targets';
    public const PI_TIERS = [0, 1, 2, 3, 4];
    public const STATION_FILTER_ALL = 'all';
    public const STATION_FILTER_ONLY = 'only';
    public const STATION_FILTER_EXCEPT = 'except';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private ?string $username = null;

    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * @var Collection<int, EveAccount>
     */
    #[ORM\OneToMany(targetEntity: EveAccount::class, mappedBy: 'user', orphanRemoval: true)]
    private Collection $eveAccounts;

    #[ORM\Column(type: 'json')]
    private array $personalCorpHangars = [];

    #[ORM\Column(type: 'json')]
    private array $personalCorpContainers = [];

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $shareBlueprints = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $shareFittings = false;

    #[ORM\Column(type: 'json', options: ['default' => '{}'])]
    private array $settings = [];

    public function __construct()
    {
        $this->eveAccounts = new ArrayCollection();
        $this->personalCorpHangars = [];
        $this->personalCorpContainers = [];
        $this->settings = [];
    }



    /**
     * @var string The hashed password
     */
    #[ORM\Column]
    private ?string $password = null;

    // API tokens issued before this moment are rejected (logout, password change)
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $apiTokensValidAfter = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->username;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_RECRUIT
        if (empty($roles)) {
            $roles[] = 'ROLE_RECRUIT';
        }

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getDisplayName(): string
    {
        return (string) $this->username;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getApiTokensValidAfter(): ?\DateTimeImmutable
    {
        return $this->apiTokensValidAfter;
    }

    public function invalidateApiTokens(): static
    {
        $this->apiTokensValidAfter = new \DateTimeImmutable();

        return $this;
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }

    public function __unserialize(array $data): void
    {
        $this->id = $data["\0".self::class."\0id"] ?? null;
        $this->username = $data["\0".self::class."\0username"] ?? null;
        $this->roles = $data["\0".self::class."\0roles"] ?? [];
        $this->password = $data["\0".self::class."\0password"] ?? null;
        $this->personalCorpHangars = $data["\0".self::class."\0personalCorpHangars"] ?? [];
        $this->personalCorpContainers = $data["\0".self::class."\0personalCorpContainers"] ?? [];
        $this->shareBlueprints = $data["\0".self::class."\0shareBlueprints"] ?? false;
        $this->shareFittings = $data["\0".self::class."\0shareFittings"] ?? false;
        $this->settings = $data["\0".self::class."\0settings"] ?? [];

        if (isset($data["\0".self::class."\0eveAccounts"])) {
            $this->eveAccounts = $data["\0".self::class."\0eveAccounts"];
        } else {
            $this->eveAccounts = new ArrayCollection();
        }
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
        // @deprecated, to be removed when upgrading to Symfony 8
    }

    /**
     * @return Collection<int, EveAccount>
     */
    public function getEveAccounts(): Collection
    {
        return $this->eveAccounts;
    }

    public function addEveAccount(EveAccount $eveAccount): static
    {
        if (!$this->eveAccounts->contains($eveAccount)) {
            $this->eveAccounts->add($eveAccount);
            $eveAccount->setUser($this);
        }

        return $this;
    }

    public function removeEveAccount(EveAccount $eveAccount): static
    {
        if ($this->eveAccounts->removeElement($eveAccount)) {
            // set the owning side to null (unless already changed)
            if ($eveAccount->getUser() === $this) {
                $eveAccount->setUser(null);
            }
        }

        return $this;
    }

    public function getPersonalCorpHangars(): array
    {
        return $this->personalCorpHangars ?? [];
    }

    public function setPersonalCorpHangars(array $personalCorpHangars): static
    {
        $this->personalCorpHangars = $personalCorpHangars;
        return $this;
    }

    public function getPersonalCorpContainers(): array
    {
        return $this->personalCorpContainers ?? [];
    }

    public function setPersonalCorpContainers(array $personalCorpContainers): static
    {
        $this->personalCorpContainers = $personalCorpContainers;
        return $this;
    }

    public function isShareBlueprints(): bool
    {
        return $this->shareBlueprints ?? false;
    }

    public function setShareBlueprints(bool $shareBlueprints): static
    {
        $this->shareBlueprints = $shareBlueprints;
        return $this;
    }

    public function isShareFittings(): bool
    {
        return $this->shareFittings;
    }

    public function setShareFittings(bool $shareFittings): static
    {
        $this->shareFittings = $shareFittings;
        return $this;
    }

    public function getSettings(): array
    {
        return $this->settings ?? [];
    }

    public function setSettings(array $settings): static
    {
        $this->settings = $settings;
        return $this;
    }

    public function getSetting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    public function setSetting(string $key, mixed $value): static
    {
        if ($this->settings === null) {
            $this->settings = [];
        }
        $this->settings[$key] = $value;
        return $this;
    }

    public function getTradingCharacterId(): ?int
    {
        $characterId = $this->getSetting(self::SETTING_TRADING_CHARACTER_ID);
        return $characterId === null ? null : (int)$characterId;
    }

    public function setTradingCharacterId(?int $characterId): static
    {
        return $this->setSetting(self::SETTING_TRADING_CHARACTER_ID, $characterId);
    }

    public function getTradingRouteMode(): string
    {
        $routeMode = (string)$this->getSetting(self::SETTING_TRADING_ROUTE_MODE, self::TRADING_ROUTE_SHORTEST);
        return in_array($routeMode, [self::TRADING_ROUTE_SHORTEST, self::TRADING_ROUTE_SECURE], true) ? $routeMode : self::TRADING_ROUTE_SHORTEST;
    }

    public function setTradingRouteMode(string $routeMode): static
    {
        return $this->setSetting(self::SETTING_TRADING_ROUTE_MODE, $routeMode);
    }

    /**
     * @return array{mode: string, marketGroupIds: list<int>, hiddenTypeIds: list<int>}
     */
    public function getStationTradingFilter(): array
    {
        $stored = $this->getSetting(self::SETTING_TRADING_STATION_FILTER, []);
        $stored = is_array($stored) ? $stored : [];
        $mode = (string)($stored['mode'] ?? self::STATION_FILTER_ALL);

        return [
            'mode' => in_array($mode, [self::STATION_FILTER_ALL, self::STATION_FILTER_ONLY, self::STATION_FILTER_EXCEPT], true) ? $mode : self::STATION_FILTER_ALL,
            'marketGroupIds' => self::_toPositiveIntList($stored['marketGroupIds'] ?? []),
            'hiddenTypeIds' => self::_toPositiveIntList($stored['hiddenTypeIds'] ?? []),
        ];
    }

    public function setStationTradingFilter(string $mode, array $marketGroupIds, array $hiddenTypeIds): static
    {
        return $this->setSetting(self::SETTING_TRADING_STATION_FILTER, [
            'mode' => $mode,
            'marketGroupIds' => self::_toPositiveIntList($marketGroupIds),
            'hiddenTypeIds' => self::_toPositiveIntList($hiddenTypeIds),
        ]);
    }

    /**
     * @return list<int> Unique positive IDs, everything else is dropped
     */
    /**
     * Characters hidden from the fitting library and skipped by the fitting import.
     *
     * @return list<int>
     */
    public function getFittingExcludedCharacterIds(): array
    {
        return self::_toPositiveIntList($this->getSetting(self::SETTING_FITTING_EXCLUDED_CHARACTER_IDS, []));
    }

    /**
     * @param array<mixed> $characterIds
     */
    public function setFittingExcludedCharacterIds(array $characterIds): static
    {
        return $this->setSetting(self::SETTING_FITTING_EXCLUDED_CHARACTER_IDS, self::_toPositiveIntList($characterIds));
    }

    public function isFittingCharacterExcluded(int $characterId): bool
    {
        return in_array($characterId, $this->getFittingExcludedCharacterIds(), true);
    }

    /**
     * @return array<int, array{min: int, max: int}>
     */
    public function getPiStockTargets(): array
    {
        return self::_normalizePiStockTargets($this->getSetting(self::SETTING_PI_STOCK_TARGETS, []));
    }

    /**
     * @param array<mixed> $targets
     */
    public function setPiStockTargets(array $targets): static
    {
        return $this->setSetting(self::SETTING_PI_STOCK_TARGETS, self::_normalizePiStockTargets($targets));
    }

    /**
     * @return array<int, array{min: int, max: int}>
     */
    private static function _normalizePiStockTargets(mixed $targets): array
    {
        $normalized = [];
        foreach (self::PI_TIERS as $tier) {
            $tierTargets = is_array($targets) && isset($targets[$tier]) && is_array($targets[$tier]) ? $targets[$tier] : [];
            $normalized[$tier] = [
                'min' => max(0, (int)($tierTargets['min'] ?? 0)),
                'max' => max(0, (int)($tierTargets['max'] ?? 0)),
            ];
        }

        return $normalized;
    }

    private static function _toPositiveIntList(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $ids = [];
        foreach ($values as $value) {
            $id = is_numeric($value) ? (int)$value : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    public function isFluidLayout(): bool
    {
        return ($this->getSetting('layout_width', 'standard')) === 'fluid';
    }
}
