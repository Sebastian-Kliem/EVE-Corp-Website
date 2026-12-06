<?php

namespace App\Service\Pi;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Static PI data from the SDE: schematics, raw resources per planet type and the planets of a system.
 */
class PiSdeCatalog
{
    private const HARVESTER_TYPE_ATTRIBUTE_ID = 709;
    private const PLANET_RESTRICTION_ATTRIBUTE_ID = 1632;
    private const PLANET_GROUP_ID = 7;

    private Connection $connection;
    /** @var array<int, string>|null */
    private ?array $planetTypeKeys = null;

    public function __construct(ManagerRegistry $doctrine)
    {
        $connection = $doctrine->getConnection('sde');
        if (!$connection instanceof Connection) {
            throw new \LogicException('Doctrine connection "sde" is not a DBAL connection.');
        }
        $this->connection = $connection;
    }

    /**
     * Schematics keyed by their output type, each output has exactly one schematic.
     *
     * @return array<int, array{schematicId: int, name: string, cycleTime: int, outputTypeId: int, outputQuantity: int, inputs: list<array{typeId: int, quantity: int}>, planetTypes: list<string>}>
     */
    public function getSchematics(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.schematicID, s.schematicName, s.cycleTime, m.typeID, m.quantity, m.isInput
             FROM planetSchematics s JOIN planetSchematicsTypeMap m ON m.schematicID = s.schematicID
             ORDER BY s.schematicID'
        );
        $planetTypesBySchematic = $this->_loadSchematicPlanetTypes();

        $schematicsById = [];
        foreach ($rows as $row) {
            $schematicId = (int)$row['schematicID'];
            if (!isset($schematicsById[$schematicId])) {
                $schematicsById[$schematicId] = [
                    'schematicId' => $schematicId,
                    'name' => (string)$row['schematicName'],
                    'cycleTime' => (int)$row['cycleTime'],
                    'outputTypeId' => 0,
                    'outputQuantity' => 0,
                    'inputs' => [],
                    'planetTypes' => $planetTypesBySchematic[$schematicId] ?? [],
                ];
            }
            if ((bool)$row['isInput']) {
                $schematicsById[$schematicId]['inputs'][] = ['typeId' => (int)$row['typeID'], 'quantity' => (int)$row['quantity']];
            } else {
                $schematicsById[$schematicId]['outputTypeId'] = (int)$row['typeID'];
                $schematicsById[$schematicId]['outputQuantity'] = (int)$row['quantity'];
            }
        }

        $schematicsByOutput = [];
        foreach ($schematicsById as $schematic) {
            $schematicsByOutput[$schematic['outputTypeId']] = $schematic;
        }

        return $schematicsByOutput;
    }

    /**
     * Raw resources (P0) that can be extracted per planet type.
     *
     * @return array<string, list<int>>
     */
    public function getPlanetResources(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT CAST(harvester.valueFloat AS INTEGER) AS resourceTypeId, CAST(restriction.valueFloat AS INTEGER) AS planetTypeId
             FROM dgmTypeAttributes harvester
             JOIN dgmTypeAttributes restriction ON restriction.typeID = harvester.typeID AND restriction.attributeID = :restrictionAttribute
             JOIN invTypes t ON t.typeID = harvester.typeID AND t.published = 1
             WHERE harvester.attributeID = :harvesterAttribute',
            ['restrictionAttribute' => self::PLANET_RESTRICTION_ATTRIBUTE_ID, 'harvesterAttribute' => self::HARVESTER_TYPE_ATTRIBUTE_ID]
        );

        $planetTypeKeys = $this->_getPlanetTypeKeys();
        $resources = [];
        foreach ($rows as $row) {
            $planetType = $planetTypeKeys[(int)$row['planetTypeId']] ?? null;
            if ($planetType === null) {
                continue;
            }
            $resources[$planetType][] = (int)$row['resourceTypeId'];
        }
        ksort($resources);

        return $resources;
    }

    /**
     * @return list<array{planetId: int, name: string, type: string, celestialIndex: int}>
     */
    public function getSystemPlanets(int $solarSystemId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT itemID, itemName, typeID, celestialIndex FROM mapDenormalize
             WHERE solarSystemID = :systemId AND groupID = :planetGroup
             ORDER BY celestialIndex',
            ['systemId' => $solarSystemId, 'planetGroup' => self::PLANET_GROUP_ID]
        );

        $planetTypeKeys = $this->_getPlanetTypeKeys();
        $planets = [];
        foreach ($rows as $row) {
            $planets[] = [
                'planetId' => (int)$row['itemID'],
                'name' => (string)$row['itemName'],
                'type' => $planetTypeKeys[(int)$row['typeID']] ?? 'unknown',
                'celestialIndex' => (int)$row['celestialIndex'],
            ];
        }

        return $planets;
    }

    /**
     * Planet types whose facilities can run each schematic (P4 only on barren and temperate planets).
     *
     * @return array<int, list<string>>
     */
    private function _loadSchematicPlanetTypes(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT p.schematicID, CAST(a.valueFloat AS INTEGER) AS planetTypeId
             FROM planetSchematicsPinMap p
             JOIN dgmTypeAttributes a ON a.typeID = p.pinTypeID AND a.attributeID = :restrictionAttribute',
            ['restrictionAttribute' => self::PLANET_RESTRICTION_ATTRIBUTE_ID]
        );

        $planetTypeKeys = $this->_getPlanetTypeKeys();
        $planetTypes = [];
        foreach ($rows as $row) {
            $planetType = $planetTypeKeys[(int)$row['planetTypeId']] ?? null;
            if ($planetType !== null) {
                $planetTypes[(int)$row['schematicID']][] = $planetType;
            }
        }
        foreach ($planetTypes as $schematicId => $types) {
            sort($types);
            $planetTypes[$schematicId] = array_values(array_unique($types));
        }

        return $planetTypes;
    }

    /**
     * Planet type IDs mapped to the keys ESI uses ("Planet (Barren)" => "barren").
     *
     * @return array<int, string>
     */
    private function _getPlanetTypeKeys(): array
    {
        if ($this->planetTypeKeys !== null) {
            return $this->planetTypeKeys;
        }

        $rows = $this->connection->fetchAllAssociative('SELECT typeID, typeName FROM invTypes WHERE groupID = :planetGroup', ['planetGroup' => self::PLANET_GROUP_ID]);
        $this->planetTypeKeys = [];
        foreach ($rows as $row) {
            if (preg_match('/\(([^)]+)\)/', (string)$row['typeName'], $matches)) {
                $this->planetTypeKeys[(int)$row['typeID']] = str_replace(' ', '_', strtolower($matches[1]));
            }
        }

        return $this->planetTypeKeys;
    }
}
