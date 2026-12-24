<?php

namespace App\Service\Eve;

use App\Service\Esi\EsiClient;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves character, corporation, alliance and faction IDs to names via ESI, cached per ID.
 */
class EveNameResolver
{
    private const CACHE_PREFIX = 'eve_name_';
    private const CACHE_TTL = 604800;
    private const CHUNK_SIZE = 1000;

    public function __construct(
        private readonly EsiClient $esiClient,
        private readonly CacheItemPoolInterface $cachePool,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * @param int[] $ids
     * @return array<int, string> id => name, unresolvable IDs are missing
     */
    public function resolve(array $ids): array
    {
        $names = [];
        $missingIds = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            $cacheItem = $this->cachePool->getItem(self::CACHE_PREFIX . $id);
            if ($cacheItem->isHit()) {
                $names[(int)$id] = (string)$cacheItem->get();
                continue;
            }
            $missingIds[] = (int)$id;
        }

        foreach (array_chunk($missingIds, self::CHUNK_SIZE) as $chunk) {
            foreach ($this->_fetchNames($chunk) as $id => $name) {
                $names[$id] = $name;
                $cacheItem = $this->cachePool->getItem(self::CACHE_PREFIX . $id);
                $cacheItem->set($name);
                $cacheItem->expiresAfter(self::CACHE_TTL);
                $this->cachePool->saveDeferred($cacheItem);
            }
        }
        $this->cachePool->commit();

        return $names;
    }

    /**
     * @param int[] $ids
     * @return array<int, string>
     */
    private function _fetchNames(array $ids): array
    {
        try {
            $data = $this->esiClient->request('POST', 'universe/names/', ['json' => $ids]);
        } catch (\Throwable $e) {
            // ESI rejects the whole request if a single ID is invalid, halving keeps the error count low
            if (count($ids) > 1) {
                return $this->_fetchNamesInHalves($ids);
            }
            $this->logger->warning(sprintf('[Names] Failed to resolve ID %d: %s', $ids[0] ?? 0, $e->getMessage()));
            return [];
        }

        $names = [];
        if (is_array($data)) {
            foreach ($data as $entry) {
                if (isset($entry['id'], $entry['name'])) {
                    $names[(int)$entry['id']] = (string)$entry['name'];
                }
            }
        }

        return $names;
    }

    /**
     * @param int[] $ids
     * @return array<int, string>
     */
    private function _fetchNamesInHalves(array $ids): array
    {
        $half = (int)ceil(count($ids) / 2);
        $names = [];
        foreach (array_chunk($ids, $half) as $part) {
            foreach ($this->_fetchNames($part) as $resolvedId => $name) {
                $names[$resolvedId] = $name;
            }
        }

        return $names;
    }
}
