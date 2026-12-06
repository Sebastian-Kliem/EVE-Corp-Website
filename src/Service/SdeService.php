<?php

namespace App\Service;

use App\Service\Eve\SecurityStatus;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

class SdeService
{
    // Known space (no wormhole systems); ESI cannot route into J-space
    public const KSPACE_MIN_SYSTEM_ID = 30000000;
    public const KSPACE_MAX_SYSTEM_ID = 30999999;

    // Planetary commodity groups: raw resources (P0) up to advanced commodities (P4)
    private const PLANETARY_TIER_BY_GROUP = [1032 => 0, 1033 => 0, 1035 => 0, 1042 => 1, 1034 => 2, 1040 => 3, 1041 => 4];

    private Connection $connection;
    private array $nameCache = [];
    private ?array $skillCatalog = null;

    private const SKILL_CATEGORY_ID = 16;
    private const SKILL_RANK_ATTRIBUTE_ID = 275;
    // Dogma attribute pairs: required skill typeID => required level
    private const REQUIRED_SKILL_ATTRIBUTES = [182 => 277, 183 => 278, 184 => 279, 1285 => 1286, 1289 => 1287, 1290 => 1288];

    public function __construct(ManagerRegistry $doctrine)
    {
        // Get the specific connection named 'sde' as configured in doctrine.yaml
        $connection = $doctrine->getConnection('sde');
        if (!$connection instanceof Connection) {
            throw new \LogicException('Doctrine connection "sde" is not a DBAL connection.');
        }
        $this->connection = $connection;
    }

    /**
     * Translates a numeric EVE typeID into its typeName.
     * If the input is not numeric (legacy data) or not found, it returns the input as is.
     */
    public function getItemName(mixed $itemId): string
    {
        if (empty($itemId)) {
            return '';
        }

        if (!is_numeric($itemId)) {
            return (string)$itemId;
        }

        $itemId = (int)$itemId;
        if (isset($this->nameCache[$itemId])) {
            return $this->nameCache[$itemId];
        }

        try {
            $name = $this->connection->fetchOne(
                'SELECT typeName FROM invTypes WHERE typeID = :id LIMIT 1',
                ['id' => $itemId]
            );

            if ($name) {
                $this->nameCache[$itemId] = $name;
                return $name;
            }
        } catch (\Exception $e) {
            // Keep going and return the ID as a string if SDE is not available or query fails
        }

        return (string)$itemId;
    }

    /**
     * Translates a numeric locationID into a name (station, solar system, etc.)
     */
    public function getLocationName(int $locationId): string
    {
        try {
            // Check if NPC station
            if ($locationId >= 60000000 && $locationId < 64000000) {
                $name = $this->connection->fetchOne(
                    'SELECT stationName FROM staStations WHERE stationID = :id LIMIT 1',
                    ['id' => $locationId]
                );
                if ($name) {
                    return $name;
                }
            }
            
            // Check if solar system
            if ($locationId >= 30000000 && $locationId < 32000000) {
                $name = $this->connection->fetchOne(
                    'SELECT solarSystemName FROM mapSolarSystems WHERE solarSystemID = :id LIMIT 1',
                    ['id' => $locationId]
                );
                if ($name) {
                    return $name;
                }
            }
        } catch (\Exception $e) {
            // Fallback
        }
        
        return 'Location #' . $locationId;
    }

    /**
     * Fetches detailed information for a solar system from the SDE database.
     */
    public function getSolarSystemInfo(int $solarSystemId): ?array
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT s.solarSystemID, s.solarSystemName, s.security, s.regionID, s.constellationID,
                        r.regionName, c.constellationName
                 FROM mapSolarSystems s
                 LEFT JOIN mapRegions r ON s.regionID = r.regionID
                 LEFT JOIN mapConstellations c ON s.constellationID = c.constellationID
                 WHERE s.solarSystemID = :id LIMIT 1',
                ['id' => $solarSystemId]
            );

            if ($row) {
                $row['solarSystemID'] = (int)$row['solarSystemID'];
                $row['security'] = (float)$row['security'];
                $row['regionID'] = (int)($row['regionID'] ?? 0);
                $row['constellationID'] = (int)($row['constellationID'] ?? 0);
                return $row;
            }
        } catch (\Exception $e) {
            // Keep going and return null on query failure
        }

        return null;
    }

    /**
     * Searches solar systems by name with a given limit.
     */
    public function searchSolarSystems(string $query, int $limit = 10): array
    {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return [];
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT s.solarSystemID, s.solarSystemName, s.security, r.regionName
                 FROM mapSolarSystems s
                 LEFT JOIN mapRegions r ON s.regionID = r.regionID
                 WHERE s.solarSystemName LIKE :query
                 ORDER BY s.solarSystemName ASC
                 LIMIT :limit',
                [
                    'query' => '%' . $trimmed . '%',
                    'limit' => $limit,
                ],
                [
                    'limit' => ParameterType::INTEGER,
                ]
            );

            $results = [];
            foreach ($rows as $row) {
                $results[] = [
                    'id' => (int)$row['solarSystemID'],
                    'name' => $row['solarSystemName'],
                    'security' => SecurityStatus::toDisplay((float)$row['security']),
                    'region' => $row['regionName'] ?? '',
                ];
            }

            return $results;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Translates a solar system name into its numeric ID.
     */
    public function getSolarSystemIdByName(string $name): ?int
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return null;
        }

        try {
            $id = $this->connection->fetchOne(
                'SELECT solarSystemID FROM mapSolarSystems WHERE solarSystemName = :name LIMIT 1',
                ['name' => $trimmed]
            );

            return $id ? (int)$id : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Searches k-space solar systems by name, prefix matches first (for route target autocomplete).
     *
     * @return array<int, array{id: int, name: string, security: float, regionName: string}>
     */
    public function searchKSpaceSolarSystems(string $query, int $limit = 15): array
    {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return [];
        }

        $escaped = addcslashes($trimmed, '\\%_');

        try {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT s.solarSystemID, s.solarSystemName, s.security, r.regionName
                 FROM mapSolarSystems s
                 LEFT JOIN mapRegions r ON s.regionID = r.regionID
                 WHERE s.solarSystemID BETWEEN :minId AND :maxId
                   AND s.solarSystemName LIKE :contains ESCAPE '\\'
                 ORDER BY CASE WHEN s.solarSystemName LIKE :prefix ESCAPE '\\' THEN 0 ELSE 1 END, s.solarSystemName
                 LIMIT " . max(1, $limit),
                [
                    'minId' => self::KSPACE_MIN_SYSTEM_ID,
                    'maxId' => self::KSPACE_MAX_SYSTEM_ID,
                    'contains' => '%' . $escaped . '%',
                    'prefix' => $escaped . '%',
                ]
            );
        } catch (\Exception $e) {
            return [];
        }

        $systems = [];
        foreach ($rows as $row) {
            $systems[] = [
                'id' => (int)$row['solarSystemID'],
                'name' => (string)$row['solarSystemName'],
                'security' => SecurityStatus::toDisplay((float)$row['security']),
                'regionName' => (string)($row['regionName'] ?? ''),
            ];
        }

        return $systems;
    }

    /**
     * Resolves a route target to a k-space system, preferring the ID picked in the autocomplete.
     *
     * @return array{id: int, name: string}|null
     */
    public function resolveKSpaceSolarSystem(?string $systemIdInput, string $systemNameInput): ?array
    {
        $systemId = null;
        if ($systemIdInput !== null && ctype_digit(trim($systemIdInput))) {
            $systemId = (int)trim($systemIdInput);
        } elseif (ctype_digit(trim($systemNameInput))) {
            $systemId = (int)trim($systemNameInput);
        } else {
            $systemId = $this->getSolarSystemIdByName($systemNameInput);
        }

        if ($systemId === null || $systemId < self::KSPACE_MIN_SYSTEM_ID || $systemId > self::KSPACE_MAX_SYSTEM_ID) {
            return null;
        }

        $info = $this->getSolarSystemInfo($systemId);
        if ($info === null) {
            return null;
        }

        return ['id' => $systemId, 'name' => (string)$info['solarSystemName']];
    }

    /**
     * Checks if a typeID belongs to a blueprint group in the SDE database.
     */
    public function isBlueprint(int $itemId): bool
    {
        try {
            $groupName = $this->connection->fetchOne(
                'SELECT g.groupName FROM invTypes t JOIN invGroups g ON t.groupID = g.groupID WHERE t.typeID = :id LIMIT 1',
                ['id' => $itemId]
            );

            if ($groupName) {
                return (bool)preg_match('/(blueprint|formula)/i', $groupName);
            }
        } catch (\Exception $e) {
            // Keep going and return false on errors
        }
        return false;
    }

    private array $categoryCache = [];

    /**
     * Categorizes an item based on its categoryID, groupID or groupName from the EVE SDE.
     * Returns: 'ship' | 'blueprint' | 'container' | 'mineral' | 'ore' | 'gas' | 'pi' | 'other'
     */
    public function getItemCategory(int $typeId): string
    {
        if (isset($this->categoryCache[$typeId])) {
            return $this->categoryCache[$typeId];
        }

        try {
            $row = $this->connection->fetchAssociative(
                'SELECT g.categoryID, g.groupID, g.groupName FROM invTypes t JOIN invGroups g ON t.groupID = g.groupID WHERE t.typeID = :id LIMIT 1',
                ['id' => $typeId]
            );

            if (!$row) {
                $this->categoryCache[$typeId] = 'other';
                return 'other';
            }

            $categoryId = (int)$row['categoryID'];
            $groupId = (int)$row['groupID'];
            $groupName = (string)$row['groupName'];

            $category = 'other';

            if ($categoryId === 6) {
                $category = 'ship';
            } elseif (preg_match('/(blueprint|formula)/i', $groupName)) {
                $category = 'blueprint';
            } elseif (preg_match('/container/i', $groupName)) {
                $category = 'container';
            } elseif ($groupId === 18) {
                $category = 'mineral';
            } elseif ($categoryId === 25) {
                $category = 'ore';
            } elseif ($groupId === 711 || $groupId === 4168) {
                $category = 'gas';
            } elseif ($categoryId === 43 || in_array($groupId, [1031, 1034, 1042], true) || preg_match('/planetary/i', $groupName)) {
                $category = 'pi';
            }

            $this->categoryCache[$typeId] = $category;
            return $category;

        } catch (\Exception $e) {
            return 'other';
        }
    }

    /**
     * Market groups of the in-game market browser that contain published items somewhere below them.
     *
     * @return list<array{id: int, parentId: ?int, name: string}>
     */
    public function getMarketGroups(): array
    {
        try {
            $groupRows = $this->connection->fetchAllAssociative('SELECT marketGroupID, parentGroupID, marketGroupName FROM invMarketGroups');
            $groupsWithItems = $this->connection->fetchFirstColumn('SELECT DISTINCT marketGroupID FROM invTypes WHERE published = 1 AND marketGroupID IS NOT NULL');
        } catch (\Exception $e) {
            return [];
        }

        $parentIds = [];
        foreach ($groupRows as $row) {
            $parentIds[(int)$row['marketGroupID']] = $row['parentGroupID'] === null ? null : (int)$row['parentGroupID'];
        }

        $visibleIds = [];
        foreach ($groupsWithItems as $groupId) {
            $this->_markGroupWithAncestors((int)$groupId, $parentIds, $visibleIds);
        }

        $groups = [];
        foreach ($groupRows as $row) {
            $groupId = (int)$row['marketGroupID'];
            if (isset($visibleIds[$groupId])) {
                $groups[] = ['id' => $groupId, 'parentId' => $parentIds[$groupId], 'name' => (string)$row['marketGroupName']];
            }
        }

        return $groups;
    }

    /**
     * Published item types in the given market groups including all of their subgroups.
     *
     * @param int[] $marketGroupIds
     * @return list<int>
     */
    public function getTypeIdsInMarketGroups(array $marketGroupIds): array
    {
        if ($marketGroupIds === []) {
            return [];
        }

        try {
            $typeIds = $this->connection->fetchFirstColumn(
                'WITH RECURSIVE selected(id) AS (
                    SELECT marketGroupID FROM invMarketGroups WHERE marketGroupID IN (:groupIds)
                    UNION SELECT g.marketGroupID FROM invMarketGroups g JOIN selected s ON g.parentGroupID = s.id
                 )
                 SELECT t.typeID FROM invTypes t JOIN selected s ON t.marketGroupID = s.id WHERE t.published = 1',
                ['groupIds' => $marketGroupIds],
                ['groupIds' => ArrayParameterType::INTEGER]
            );
        } catch (\Exception $e) {
            return [];
        }

        $result = [];
        foreach ($typeIds as $typeId) {
            $result[] = (int)$typeId;
        }

        return $result;
    }

    /**
     * @param array<int, ?int> $parentIds
     * @param array<int, true> $visibleIds
     */
    private function _markGroupWithAncestors(int $groupId, array $parentIds, array &$visibleIds): void
    {
        $currentId = $groupId;
        while ($currentId !== null && !isset($visibleIds[$currentId]) && array_key_exists($currentId, $parentIds)) {
            $visibleIds[$currentId] = true;
            $currentId = $parentIds[$currentId];
        }
    }

    /**
     * Published skills with their in-game skill group and rank (training time multiplier).
     *
     * @return array<int, array{groupId: int, groupName: string, rank: float}>
     */
    public function getSkillCatalog(): array
    {
        if ($this->skillCatalog !== null) {
            return $this->skillCatalog;
        }

        $this->skillCatalog = [];
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT t.typeID, g.groupID, g.groupName, COALESCE(a.valueFloat, a.valueInt, 1) AS skillRank
                 FROM invTypes t
                 JOIN invGroups g ON t.groupID = g.groupID
                 LEFT JOIN dgmTypeAttributes a ON a.typeID = t.typeID AND a.attributeID = :rankAttribute
                 WHERE g.categoryID = :skillCategory AND g.published = 1 AND t.published = 1',
                ['rankAttribute' => self::SKILL_RANK_ATTRIBUTE_ID, 'skillCategory' => self::SKILL_CATEGORY_ID]
            );
        } catch (\Exception $e) {
            return $this->skillCatalog;
        }

        foreach ($rows as $row) {
            $this->skillCatalog[(int) $row['typeID']] = [
                'groupId' => (int) $row['groupID'],
                'groupName' => (string) $row['groupName'],
                'rank' => (float) $row['skillRank'],
            ];
        }

        return $this->skillCatalog;
    }

    /**
     * Direct skill requirements of the given types (no prerequisite chains).
     *
     * @param int[] $typeIds
     * @return array<int, array<int, int>> Map of typeId => [skillId => level]
     */
    public function getRequiredSkills(array $typeIds): array
    {
        $typeIds = array_values(array_unique(array_filter(array_map('intval', $typeIds))));
        if (empty($typeIds)) {
            return [];
        }

        $attributeIds = [];
        foreach (self::REQUIRED_SKILL_ATTRIBUTES as $skillAttributeId => $levelAttributeId) {
            $attributeIds[] = $skillAttributeId;
            $attributeIds[] = $levelAttributeId;
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT typeID, attributeID, COALESCE(valueInt, valueFloat) AS value
                 FROM dgmTypeAttributes
                 WHERE typeID IN (:typeIds) AND attributeID IN (:attributeIds)',
                ['typeIds' => $typeIds, 'attributeIds' => $attributeIds],
                ['typeIds' => ArrayParameterType::INTEGER, 'attributeIds' => ArrayParameterType::INTEGER]
            );
        } catch (\Exception $e) {
            return [];
        }

        $attributesByType = [];
        foreach ($rows as $row) {
            $attributesByType[(int) $row['typeID']][(int) $row['attributeID']] = (int) $row['value'];
        }

        $requirements = [];
        foreach ($attributesByType as $typeId => $attributes) {
            foreach (self::REQUIRED_SKILL_ATTRIBUTES as $skillAttributeId => $levelAttributeId) {
                $skillId = $attributes[$skillAttributeId] ?? 0;
                if ($skillId <= 0) {
                    continue;
                }
                $requirements[$typeId][$skillId] = max(1, $attributes[$levelAttributeId] ?? 1);
            }
        }

        return $requirements;
    }

    /**
     * Checks if a typeID belongs to a ship group (categoryID = 6) in the SDE database.
     */
    public function isShip(int $typeId): bool
    {
        return $this->getItemCategory($typeId) === 'ship';
    }

    /**
     * Checks if a typeID belongs to a container group in the SDE database.
     */
    public function isContainer(int $typeId): bool
    {
        return $this->getItemCategory($typeId) === 'container';
    }

    /**
     * Searches for items in the SDE database by name.
     * Returns an array of items matching the query.
     */
    public function searchItems(string $query, int $limit = 50): array
    {
        $cleanedQuery = trim(str_replace('*', '', $query));
        if (strlen($cleanedQuery) < 2) {
            return [];
        }

        try {
            $results = $this->connection->fetchAllAssociative(
                'SELECT t.typeID as id, t.typeName as name, g.groupName 
                 FROM invTypes t 
                 JOIN invGroups g ON t.groupID = g.groupID 
                 WHERE t.published = 1 AND t.typeName LIKE :likeQuery 
                 ORDER BY 
                    CASE 
                        WHEN g.categoryID = 91 OR g.groupName LIKE \'%SKIN%\' OR t.typeName LIKE \'% SKIN%\' OR t.typeName LIKE \'% SKIN\' THEN 1 
                        ELSE 0 
                    END ASC,
                    CASE 
                        WHEN LOWER(t.typeName) = LOWER(:exactQuery) THEN 0 
                        WHEN LOWER(t.typeName) LIKE LOWER(:prefixQuery) THEN 1 
                        ELSE 2 
                    END ASC,
                    LENGTH(t.typeName) ASC,
                    t.typeName ASC 
                 LIMIT :limit',
                [
                    'likeQuery' => '%' . $cleanedQuery . '%',
                    'exactQuery' => $cleanedQuery,
                    'prefixQuery' => $cleanedQuery . '%',
                    'limit' => $limit,
                ],
                [
                    'limit' => ParameterType::INTEGER
                ]
            );

            $formattedItems = [];
            foreach ($results as $row) {
                $isBlueprint = (bool)preg_match('/blueprint/i', $row['groupName'] ?? '');
                $formattedItems[] = [
                    'id' => (int)$row['id'],
                    'name' => $row['name'],
                    'variation' => $isBlueprint ? 'bp' : 'icon',
                ];
            }

            return $formattedItems;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Resolves a list of item names to their typeIDs.
     * @param string[] $names
     * @return array Map of lowercase item name => SDE data
     */
    public function resolveItemNames(array $names): array
    {
        if (empty($names)) {
            return [];
        }

        // Clean names
        $names = array_unique(array_filter(array_map(fn($n) => trim(str_replace('*', '', (string)$n)), $names)));
        if (empty($names)) {
            return [];
        }

        try {
            $placeholders = implode(',', array_fill(0, count($names), '?'));
            $stmt = $this->connection->prepare(
                "SELECT t.typeID as id, t.typeName as name, g.groupName 
                 FROM invTypes t 
                 JOIN invGroups g ON t.groupID = g.groupID 
                 WHERE t.published = 1 AND t.typeName IN ($placeholders)"
            );
            $result = $stmt->executeQuery(array_values($names));
            $rows = $result->fetchAllAssociative();

            $resolved = [];
            foreach ($rows as $row) {
                $isBlueprint = (bool)preg_match('/blueprint/i', $row['groupName'] ?? '');
                $resolved[strtolower($row['name'])] = [
                    'id' => (int)$row['id'],
                    'name' => $row['name'],
                    'variation' => $isBlueprint ? 'bp' : 'icon',
                ];
            }
            return $resolved;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Checks if a typeID is a valid item ID in the SDE database.
     */
    public function isValidItem(mixed $itemId): bool
    {
        if (empty($itemId) || !is_numeric($itemId)) {
            return false;
        }

        $itemId = (int)$itemId;

        try {
            $exists = $this->connection->fetchOne(
                'SELECT 1 FROM invTypes WHERE typeID = :id LIMIT 1',
                ['id' => $itemId]
            );

            return (bool)$exists;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function filterCustomizableTypeIds(array $typeIds): array
    {
        $typeIds = array_values(array_unique(array_filter(array_map('intval', $typeIds))));
        if (empty($typeIds)) {
            return [];
        }

        try {
            $placeholders = implode(',', array_fill(0, count($typeIds), '?'));
            $stmt = $this->connection->prepare(
                "SELECT DISTINCT t.typeid FROM invTypes t 
                 JOIN invGroups g ON t.groupid = g.groupid 
                 WHERE t.typeid IN ($placeholders) 
                   AND (g.categoryid = 6 OR g.groupid IN (12, 340, 448, 649))"
            );
            
            $result = $stmt->executeQuery($typeIds);
            return array_map('intval', $result->fetchFirstColumn());
        } catch (\Exception $e) {
            return [];
        }
    }

    public function getBlueprintDetails(int $blueprintTypeId, int $activityId): array
    {
        // Map ESI activity ID to SDE activity ID
        $sdeActivityId = $activityId;
        if ($activityId === 9) {
            $sdeActivityId = 11; // Reactions
        } elseif ($activityId === 7 || $activityId === 8) {
            $sdeActivityId = 8; // Invention / Reverse Engineering
        }

        try {
            $materials = $this->connection->fetchAllAssociative(
                'SELECT materialTypeID as typeId, quantity FROM industryActivityMaterials WHERE typeID = :bpId AND activityID = :actId',
                ['bpId' => $blueprintTypeId, 'actId' => $sdeActivityId]
            );
            
            $products = $this->connection->fetchAllAssociative(
                'SELECT productTypeID as typeId, quantity FROM industryActivityProducts WHERE typeID = :bpId AND activityID = :actId',
                ['bpId' => $blueprintTypeId, 'actId' => $sdeActivityId]
            );

            // Fetch names for all types in one go to be fast
            $typeIds = [];
            foreach ($materials as $m) {
                $typeIds[] = (int)$m['typeId'];
            }
            foreach ($products as $p) {
                $typeIds[] = (int)$p['typeId'];
            }
            $typeIds = array_unique($typeIds);
            
            $names = [];
            if (!empty($typeIds)) {
                $placeholders = implode(',', array_fill(0, count($typeIds), '?'));
                $stmt = $this->connection->prepare(
                    "SELECT typeID, typeName FROM invTypes WHERE typeID IN ($placeholders)"
                );
                $result = $stmt->executeQuery($typeIds);
                foreach ($result->fetchAllAssociative() as $row) {
                    $names[(int)$row['typeID']] = $row['typeName'];
                }
            }

            $mappedMaterials = [];
            foreach ($materials as $m) {
                $tId = (int)$m['typeId'];
                $mappedMaterials[] = [
                    'typeId' => $tId,
                    'name' => $names[$tId] ?? ('Item #' . $tId),
                    'quantity' => (int)$m['quantity']
                ];
            }

            $mappedProducts = [];
            foreach ($products as $p) {
                $tId = (int)$p['typeId'];
                $mappedProducts[] = [
                    'typeId' => $tId,
                    'name' => $names[$tId] ?? ('Item #' . $tId),
                    'quantity' => (int)$p['quantity']
                ];
            }

            return [
                'materials' => $mappedMaterials,
                'products' => $mappedProducts
            ];
        } catch (\Exception $e) {
            return [
                'materials' => [],
                'products' => []
            ];
        }
    }

    public function getSchematicDetails(int $schematicId): ?array
    {
        try {
            $schematic = $this->connection->fetchAssociative(
                'SELECT schematicName, cycleTime FROM planetSchematics WHERE schematicID = :id LIMIT 1',
                ['id' => $schematicId]
            );

            if (!$schematic) {
                return null;
            }

            $types = $this->connection->fetchAllAssociative(
                'SELECT t.typeID, t.typeName, m.quantity, m.isInput 
                 FROM planetSchematicsTypeMap m 
                 JOIN invTypes t ON m.typeID = t.typeID 
                 WHERE m.schematicID = :id',
                ['id' => $schematicId]
            );

            $inputs = [];
            $outputs = [];

            foreach ($types as $row) {
                $item = [
                    'type_id' => (int)$row['typeID'],
                    'name' => $row['typeName'],
                    'quantity' => (int)$row['quantity'],
                ];
                if ($row['isInput']) {
                    $inputs[] = $item;
                } else {
                    $outputs[] = $item;
                }
            }

            return [
                'name' => $schematic['schematicName'],
                'cycleTime' => (int)$schematic['cycleTime'],
                'inputs' => $inputs,
                'outputs' => $outputs,
            ];
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * All published planetary commodities with their processing tier (0 = raw resource, 4 = advanced).
     *
     * @return list<array{typeId: int, name: string, tier: int, volume: float}>
     */
    public function getPlanetaryCommodities(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT t.typeID, t.typeName, t.groupID, t.volume FROM invTypes t
                 WHERE t.published = 1 AND t.groupID IN (:groupIds)
                 ORDER BY t.typeName',
                ['groupIds' => array_keys(self::PLANETARY_TIER_BY_GROUP)],
                ['groupIds' => ArrayParameterType::INTEGER]
            );
        } catch (\Exception $e) {
            return [];
        }

        $commodities = [];
        foreach ($rows as $row) {
            $commodities[] = [
                'typeId' => (int)$row['typeID'],
                'name' => (string)$row['typeName'],
                'tier' => self::PLANETARY_TIER_BY_GROUP[(int)$row['groupID']],
                'volume' => (float)$row['volume'],
            ];
        }

        return $commodities;
    }

    /**
     * Returns all type IDs belonging to Gas, Ore/Ice, Blue Loot, Hacking & Salvaging categories.
     * @return int[]
     */
    public function getPerformanceTypeIds(): array
    {
        try {
            return array_map('intval', $this->connection->fetchFirstColumn(
                "SELECT t.typeID FROM invTypes t JOIN invGroups g ON t.groupID = g.groupID 
                 WHERE g.categoryID = 25 
                    OR g.groupID IN (711, 4168, 880, 754, 966, 333, 728, 729, 730, 731, 732, 733, 734, 735, 979, 1304, 367776) 
                    OR t.typeID IN (33577, 33539, 33521, 33527, 33536, 33543, 33545, 33546, 33547, 33548, 33556, 33558, 33560, 33562, 33564, 33566, 57442, 57443, 57444, 57445, 57446, 57447, 57448, 57449, 57450, 57451, 57452)"
            ));
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Returns all type IDs belonging to blueprints or reaction formulas.
     * @return int[]
     */
    public function getAllBlueprintTypeIds(): array
    {
        try {
            return array_map('intval', $this->connection->fetchFirstColumn(
                "SELECT t.typeID FROM invTypes t JOIN invGroups g ON t.groupID = g.groupID 
                 WHERE g.groupName LIKE '%blueprint%' OR g.groupName LIKE '%formula%'"
            ));
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Region IDs of known space (incl. Pochven), wormhole and abyssal regions have no public market or contracts.
     * @return int[]
     */
    public function getKnownSpaceRegionIds(): array
    {
        try {
            $regionIds = [];
            foreach ($this->connection->fetchFirstColumn('SELECT regionID FROM mapRegions WHERE regionID BETWEEN 10000000 AND 10999999 ORDER BY regionID') as $regionId) {
                $regionIds[] = (int)$regionId;
            }
            return $regionIds;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Resolves the market category and product type ID of the item produced by the blueprint.
     */
    public function getBlueprintProductInfo(int $blueprintTypeId): array
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT p.productTypeID, g.categoryID, g.groupName FROM industryActivityProducts p 
                 JOIN invTypes t ON p.productTypeID = t.typeID 
                 JOIN invGroups g ON t.groupID = g.groupID 
                 WHERE p.typeID = :bpId AND p.activityID IN (1, 11) 
                 LIMIT 1',
                ['bpId' => $blueprintTypeId]
            );

            if (!$row) {
                return [
                    'productId' => $blueprintTypeId,
                    'category' => 'Sonstiges'
                ];
            }

            $productId = (int)$row['productTypeID'];
            $categoryId = (int)$row['categoryID'];
            $groupName = (string)$row['groupName'];

            $category = 'Sonstiges';
            if ($categoryId === 6) {
                $category = 'Schiffe';
            }
            if ($categoryId === 7) {
                $category = 'Module';
            }
            if ($categoryId === 8) {
                $category = 'Munition';
            }
            if ($categoryId === 18) {
                $category = 'Drohnen';
            }
            if ($categoryId === 32) {
                $category = 'Subsysteme';
            }
            if ($categoryId === 4 || $categoryId === 9 || str_contains(strtolower($groupName), 'component') || str_contains(strtolower($groupName), 'reaction') || str_contains(strtolower($groupName), 'polymer')) {
                $category = 'Komponenten & Reaktionen';
            }

            return [
                'productId' => $productId,
                'category' => $category
            ];
        } catch (\Exception $e) {
            return [
                'productId' => $blueprintTypeId,
                'category' => 'Sonstiges'
            ];
        }
    }

    private const PACKAGED_SHIP_VOLUMES_BY_GROUP = [
        25 => 2500.0,   // Frigate
        324 => 2500.0,  // Assault Frigate
        830 => 2500.0,  // Covert Ops
        893 => 2500.0,  // Electronic Attack Ship
        1283 => 2500.0, // Expedition Frigate
        831 => 2500.0,  // Interceptor
        1527 => 2500.0, // Logistics Frigate
        834 => 2500.0,  // Stealth Bomber
        1022 => 2500.0, // Prototype Exploration Ship
        237 => 2500.0,  // Corvette
        29 => 500.0,    // Capsule
        31 => 500.0,    // Shuttle
        420 => 5000.0,  // Destroyer
        541 => 5000.0,  // Interdictor
        1534 => 5000.0, // Command Destroyer
        1305 => 5000.0, // Tactical Destroyer
        26 => 10000.0,  // Cruiser
        358 => 10000.0, // Heavy Assault Cruiser
        894 => 10000.0, // Heavy Interdiction Cruiser
        832 => 10000.0, // Logistics
        833 => 10000.0, // Force Recon Ship
        906 => 10000.0, // Combat Recon Ship
        963 => 10000.0, // Strategic Cruiser
        1972 => 10000.0,// Flag Cruiser
        463 => 3750.0,  // Mining Barge
        543 => 3750.0,  // Exhumer
        419 => 15000.0, // Combat Battlecruiser
        1201 => 15000.0,// Attack Battlecruiser
        540 => 15000.0, // Command Ship
        27 => 50000.0,  // Battleship
        898 => 50000.0, // Black Ops
        900 => 50000.0, // Marauder
        381 => 50000.0, // Elite Battleship
        28 => 20000.0,  // Hauler
        380 => 20000.0, // Deep Space Transport
        1202 => 20000.0,// Blockade Runner
        5087 => 20000.0,// Special Edition Yachts
        941 => 500000.0,// Industrial Command Ship (Orca)
        4902 => 500000.0,// Expedition Command Ship
        883 => 1000000.0,// Capital Industrial Ship (Rorqual)
        513 => 1000000.0,// Freighter
        902 => 1000000.0,// Jump Freighter
        547 => 1000000.0,// Carrier
        5120 => 1000000.0,// Command Carrier
        485 => 1000000.0,// Dreadnought
        4594 => 1000000.0,// Lancer Dreadnought
        1538 => 1000000.0,// Force Auxiliary
        659 => 2500000.0,// Supercarrier
        30 => 10000000.0,// Titan
    ];

    /**
     * Resolves the volume of an item from the SDE (packaged or unpackaged).
     */
    public function getItemVolume(int $typeId, bool $packaged = true): float
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT t.volume, t.groupID, g.categoryID 
                 FROM invTypes t 
                 JOIN invGroups g ON t.groupID = g.groupID 
                 WHERE t.typeID = :id LIMIT 1',
                ['id' => $typeId]
            );

            if (!$row) {
                return 0.0;
            }

            $volume = (float)($row['volume'] ?? 0.0);
            $categoryId = (int)($row['categoryID'] ?? 0);
            $groupId = (int)($row['groupID'] ?? 0);

            if ($packaged && $categoryId === 6 && isset(self::PACKAGED_SHIP_VOLUMES_BY_GROUP[$groupId])) {
                return self::PACKAGED_SHIP_VOLUMES_BY_GROUP[$groupId];
            }

            return $volume;
        } catch (\Exception $e) {
            return 0.0;
        }
    }

    /**
     * Compressed counterpart of raw ore, ice and gas types (1:1 in units, only the volume shrinks).
     *
     * @param int[] $typeIds
     * @return array<int, int> raw type id => compressed type id
     */
    public function getCompressedTypeIds(array $typeIds): array
    {
        if (empty($typeIds)) {
            return [];
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT typeID, compressedTypeID FROM compressibleTypes WHERE typeID IN (:ids)',
                ['ids' => array_values(array_map('intval', $typeIds))],
                ['ids' => ArrayParameterType::INTEGER]
            );
        } catch (\Exception $e) {
            return [];
        }

        $compressedTypeIds = [];
        foreach ($rows as $row) {
            $compressedTypeIds[(int) $row['typeID']] = (int) $row['compressedTypeID'];
        }

        return $compressedTypeIds;
    }

    /**
     * Batch retrieves comprehensive SDE details for an array of typeIDs.
     * @param int[] $typeIds
     * @return array<int, array> Map of typeId => details
     */
    public function getItemsDetails(array $typeIds): array
    {
        $typeIds = array_values(array_unique(array_filter(array_map('intval', $typeIds))));
        if (empty($typeIds)) {
            return [];
        }

        try {
            $placeholders = implode(',', array_fill(0, count($typeIds), '?'));
            $stmt = $this->connection->prepare(
                "SELECT t.typeID, t.typeName, t.volume, t.mass, t.capacity, t.groupID, g.groupName, g.categoryID, c.categoryName
                 FROM invTypes t
                 JOIN invGroups g ON t.groupID = g.groupID
                 JOIN invCategories c ON g.categoryID = c.categoryID
                 WHERE t.typeID IN ($placeholders)"
            );
            $result = $stmt->executeQuery($typeIds);
            $rows = $result->fetchAllAssociative();

            // Fetch fitting slot effects for modules if any
            $slotMap = $this->_fetchSlotEffectsForTypeIds($typeIds);

            $details = [];
            foreach ($rows as $row) {
                $typeId = (int)$row['typeID'];
                $categoryId = (int)$row['categoryID'];
                $groupId = (int)$row['groupID'];
                $rawVolume = (float)$row['volume'];
                $packagedVolume = $rawVolume;

                if ($categoryId === 6 && isset(self::PACKAGED_SHIP_VOLUMES_BY_GROUP[$groupId])) {
                    $packagedVolume = self::PACKAGED_SHIP_VOLUMES_BY_GROUP[$groupId];
                }

                $slot = 'cargo';
                if ($categoryId === 6) {
                    $slot = 'hull';
                } elseif (isset($slotMap[$typeId])) {
                    $slot = $slotMap[$typeId];
                } elseif ($categoryId === 18) {
                    $slot = 'drone';
                } elseif ($categoryId === 87) {
                    $slot = 'fighter';
                } elseif ($categoryId === 32) {
                    $slot = 'subsystem';
                } elseif ($categoryId === 8) {
                    $slot = 'charge';
                }

                $isBlueprint = (bool)preg_match('/(blueprint|formula)/i', $row['groupName'] ?? '');

                $details[$typeId] = [
                    'typeId' => $typeId,
                    'name' => $row['typeName'],
                    'groupId' => $groupId,
                    'groupName' => $row['groupName'],
                    'categoryId' => $categoryId,
                    'categoryName' => $row['categoryName'],
                    'volume' => $rawVolume,
                    'packagedVolume' => $packagedVolume,
                    'slot' => $slot,
                    'variation' => $isBlueprint ? 'bp' : 'icon',
                ];
            }

            return $details;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Helper to fetch slot effects for typeIDs.
     */
    private function _fetchSlotEffectsForTypeIds(array $typeIds): array
    {
        if (empty($typeIds)) {
            return [];
        }

        try {
            $placeholders = implode(',', array_fill(0, count($typeIds), '?'));
            $stmt = $this->connection->prepare(
                "SELECT te.typeID, te.effectID
                 FROM dgmTypeEffects te
                 WHERE te.typeID IN ($placeholders) AND te.effectID IN (11, 12, 13, 2663, 3772)"
            );
            $result = $stmt->executeQuery($typeIds);
            $rows = $result->fetchAllAssociative();

            $map = [];
            foreach ($rows as $row) {
                $tId = (int)$row['typeID'];
                $eId = (int)$row['effectID'];
                if ($eId === 12) {
                    $map[$tId] = 'high';
                } elseif ($eId === 13) {
                    $map[$tId] = 'med';
                } elseif ($eId === 11) {
                    $map[$tId] = 'low';
                } elseif ($eId === 2663) {
                    $map[$tId] = 'rig';
                } elseif ($eId === 3772) {
                    $map[$tId] = 'subsystem';
                }
            }

            return $map;
        } catch (\Exception $e) {
            return [];
        }
    }
}


