<?php

declare(strict_types=1);

namespace Vasco\FirestoreCache;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\CollectionReference;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Symfony Cache adapter for Google Cloud Firestore.
 *
 * Features:
 * - PSR-6 compliant cache implementation
 * - Tag-aware caching for group invalidation
 * - Automatic pruning of expired entries
 * - Optional gzip compression to reduce storage costs
 * - Cache versioning for automatic invalidation
 * - Namespace support for multi-tenant applications
 */
final class FirestoreAdapter implements CacheItemPoolInterface, TagAwareCacheInterface, PruneableInterface, LoggerAwareInterface
{
    private const DEFAULT_COLLECTION = 'symfony_cache';
    private const TAGS_COLLECTION = 'symfony_cache_tags';
    private const DEFAULT_LIFETIME = 3600; // 1 hour
    private const MAX_BATCH_SIZE = 500; // Firestore limit

    private FirestoreClient $firestore;
    private CollectionReference $collection;
    private CollectionReference $tagsCollection;

    /** @var array<string, FirestoreCacheItem> */
    private array $deferred = [];

    private LoggerInterface $logger;
    private bool $compressionEnabled;
    private int $version;
    private int $maxBatchSize;

    /**
     * @param array<string, mixed> $options Configuration options:
     *   - collection: Firestore collection name (default: symfony_cache)
     *   - compression: Enable gzip compression (default: true)
     *   - version: Cache version for invalidation (default: 1)
     *   - max_batch_size: Maximum items per batch (default: 500)
     *   - keyFilePath: Path to service account key file (optional)
     *   - authCache: PSR-6 cache for auth tokens (optional)
     */
    public function __construct(
        private readonly string $projectId,
        private readonly string $namespace = 'default',
        private readonly int $defaultLifetime = self::DEFAULT_LIFETIME,
        array $options = []
    ) {
        $this->logger = new NullLogger();
        $this->compressionEnabled = $options['compression'] ?? true;
        $this->version = $options['version'] ?? 1;
        $this->maxBatchSize = min($options['max_batch_size'] ?? self::MAX_BATCH_SIZE, self::MAX_BATCH_SIZE);

        $firestoreConfig = [
            'projectId' => $this->projectId,
        ];

        if (isset($options['keyFilePath'])) {
            $firestoreConfig['keyFilePath'] = $options['keyFilePath'];
        }

        if (isset($options['authCache'])) {
            $firestoreConfig['authCache'] = $options['authCache'];
        }

        $this->firestore = new FirestoreClient($firestoreConfig);

        $collectionName = $options['collection'] ?? self::DEFAULT_COLLECTION;
        $this->collection = $this->firestore->collection($collectionName);
        $this->tagsCollection = $this->firestore->collection(self::TAGS_COLLECTION);
    }

    /**
     * {@inheritdoc}
     */
    public function getItem(string $key): CacheItemInterface
    {
        $this->validateKey($key);

        // Check deferred items first
        if (isset($this->deferred[$key])) {
            return clone $this->deferred[$key];
        }

        $item = new FirestoreCacheItem($key);

        try {
            $document = $this->collection->document($this->getDocumentId($key))->snapshot();

            if (!$document->exists()) {
                $item->markAsMiss();
                return $item;
            }

            $data = $document->data();

            // Check version
            if (($data['version'] ?? 0) !== $this->version) {
                $this->logger->debug('Cache version mismatch', ['key' => $key]);
                $item->markAsMiss();
                return $item;
            }

            // Check expiry
            $expiresAt = $data['expiresAt'] ?? null;
            if ($expiresAt !== null && $expiresAt <= time()) {
                $this->logger->debug('Cache item expired', ['key' => $key]);
                $item->markAsMiss();
                return $item;
            }

            // Decompress if needed
            $value = $data['value'] ?? null;
            if ($data['compressed'] ?? false) {
                $decompressed = @gzdecode($value);
                if ($decompressed === false) {
                    $this->logger->error('Failed to decompress cache value', ['key' => $key]);
                    $item->markAsMiss();
                    return $item;
                }
                $value = $decompressed;
            }

            // Unserialize
            $unserialized = @unserialize($value);
            if ($unserialized === false && $value !== serialize(false)) {
                $this->logger->error('Failed to unserialize cache value', ['key' => $key]);
                $item->markAsMiss();
                return $item;
            }

            $item->set($unserialized);
            $item->markAsHit();

            if ($expiresAt !== null) {
                $item->expiresAt(new \DateTimeImmutable('@' . $expiresAt));
            }

            // Restore tags
            if (isset($data['tags']) && is_array($data['tags'])) {
                $item->tag($data['tags']);
            }

        } catch (\Throwable $e) {
            $this->logger->error('Failed to get cache item', [
                'key' => $key,
                'exception' => $e->getMessage(),
            ]);
            $item->markAsMiss();
        }

        return $item;
    }

    /**
     * {@inheritdoc}
     */
    public function getItems(array $keys = []): iterable
    {
        foreach ($keys as $key) {
            $this->validateKey($key);
            yield $key => $this->getItem($key);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    /**
     * {@inheritdoc}
     */
    public function clear(string $prefix = ''): bool
    {
        try {
            if ($prefix === '') {
                // Delete all documents in the collection
                $this->deleteCollection($this->collection, $this->maxBatchSize);
                $this->deleteCollection($this->tagsCollection, $this->maxBatchSize);
            } else {
                // Delete documents matching prefix
                $fullPrefix = $this->namespace . ':' . $prefix;
                $documents = $this->collection
                    ->where('__name__', '>=', $fullPrefix)
                    ->where('__name__', '<', $fullPrefix . '~')
                    ->documents();

                $batch = $this->firestore->batch();
                $count = 0;

                foreach ($documents as $document) {
                    $batch->delete($document->reference());
                    $count++;

                    if ($count >= $this->maxBatchSize) {
                        $batch->commit();
                        $batch = $this->firestore->batch();
                        $count = 0;
                    }
                }

                if ($count > 0) {
                    $batch->commit();
                }
            }

            $this->deferred = [];
            return true;

        } catch (\Throwable $e) {
            $this->logger->error('Failed to clear cache', [
                'prefix' => $prefix,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteItem(string $key): bool
    {
        $this->validateKey($key);
        unset($this->deferred[$key]);

        try {
            $this->collection->document($this->getDocumentId($key))->delete();
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete cache item', [
                'key' => $key,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteItems(array $keys): bool
    {
        $success = true;

        foreach ($keys as $key) {
            if (!$this->deleteItem($key)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * {@inheritdoc}
     */
    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof FirestoreCacheItem) {
            throw new \InvalidArgumentException('Cache item must be an instance of FirestoreCacheItem');
        }

        return $this->saveItem($item);
    }

    /**
     * {@inheritdoc}
     */
    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$item instanceof FirestoreCacheItem) {
            throw new \InvalidArgumentException('Cache item must be an instance of FirestoreCacheItem');
        }

        $this->deferred[$item->getKey()] = $item;
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function commit(): bool
    {
        $success = true;

        try {
            if (empty($this->deferred)) {
                return true;
            }

            $batch = $this->firestore->batch();
            $count = 0;

            foreach ($this->deferred as $item) {
                $documentRef = $this->collection->document($this->getDocumentId($item->getKey()));
                $data = $this->prepareItemData($item);

                $batch->set($documentRef, $data);
                $count++;

                if ($count >= $this->maxBatchSize) {
                    $batch->commit();
                    $batch = $this->firestore->batch();
                    $count = 0;
                }
            }

            if ($count > 0) {
                $batch->commit();
            }

            // Handle tags
            foreach ($this->deferred as $item) {
                if (!empty($item->getTags())) {
                    $this->saveTags($item->getKey(), $item->getTags());
                }
            }

            $this->deferred = [];

        } catch (\Throwable $e) {
            $this->logger->error('Failed to commit deferred cache items', [
                'exception' => $e->getMessage(),
            ]);
            $success = false;
        }

        return $success;
    }

    /**
     * {@inheritdoc}
     */
    public function invalidateTags(array $tags): bool
    {
        try {
            $keysToDelete = [];

            foreach ($tags as $tag) {
                $tagDoc = $this->tagsCollection->document($this->getTagDocumentId($tag))->snapshot();

                if ($tagDoc->exists()) {
                    $data = $tagDoc->data();
                    $items = $data['items'] ?? [];
                    $keysToDelete = array_merge($keysToDelete, $items);
                }
            }

            $keysToDelete = array_unique($keysToDelete);

            // Delete cache items
            if (!empty($keysToDelete)) {
                $this->deleteItems($keysToDelete);
            }

            // Delete tag documents
            foreach ($tags as $tag) {
                $this->tagsCollection->document($this->getTagDocumentId($tag))->delete();
            }

            return true;

        } catch (\Throwable $e) {
            $this->logger->error('Failed to invalidate tags', [
                'tags' => $tags,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function prune(): bool
    {
        try {
            $now = time();
            $documents = $this->collection
                ->where('expiresAt', '<=', $now)
                ->documents();

            $batch = $this->firestore->batch();
            $count = 0;

            foreach ($documents as $document) {
                $batch->delete($document->reference());
                $count++;

                if ($count >= $this->maxBatchSize) {
                    $batch->commit();
                    $batch = $this->firestore->batch();
                    $count = 0;
                }
            }

            if ($count > 0) {
                $batch->commit();
            }

            $this->logger->info('Pruned expired cache entries', ['count' => $count]);

            return true;

        } catch (\Throwable $e) {
            $this->logger->error('Failed to prune cache', [
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Save a single cache item to Firestore.
     */
    private function saveItem(FirestoreCacheItem $item): bool
    {
        try {
            $documentRef = $this->collection->document($this->getDocumentId($item->getKey()));
            $data = $this->prepareItemData($item);

            $documentRef->set($data);

            // Save tags
            if (!empty($item->getTags())) {
                $this->saveTags($item->getKey(), $item->getTags());
            }

            return true;

        } catch (\Throwable $e) {
            $this->logger->error('Failed to save cache item', [
                'key' => $item->getKey(),
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Prepare cache item data for Firestore storage.
     *
     * @return array<string, mixed>
     */
    private function prepareItemData(FirestoreCacheItem $item): array
    {
        $value = serialize($item->get());

        // Compress if enabled
        $compressed = false;
        if ($this->compressionEnabled) {
            $compressedValue = gzencode($value, 6);
            if ($compressedValue !== false) {
                $value = $compressedValue;
                $compressed = true;
            }
        }

        $expiresAt = $item->getExpiryTimestamp();
        if ($expiresAt === null && $this->defaultLifetime > 0) {
            $expiresAt = time() + $this->defaultLifetime;
        }

        return [
            'value' => $value,
            'expiresAt' => $expiresAt,
            'compressed' => $compressed,
            'version' => $this->version,
            'tags' => $item->getTags(),
            'createdAt' => time(),
        ];
    }

    /**
     * Save tags for a cache item.
     *
     * @param array<string> $tags
     */
    private function saveTags(string $key, array $tags): void
    {
        foreach ($tags as $tag) {
            try {
                $tagDocRef = $this->tagsCollection->document($this->getTagDocumentId($tag));
                $tagDoc = $tagDocRef->snapshot();

                $items = [];
                if ($tagDoc->exists()) {
                    $data = $tagDoc->data();
                    $items = $data['items'] ?? [];
                }

                if (!in_array($key, $items, true)) {
                    $items[] = $key;
                    $tagDocRef->set(['items' => $items]);
                }

            } catch (\Throwable $e) {
                $this->logger->error('Failed to save tag', [
                    'key' => $key,
                    'tag' => $tag,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Delete all documents in a collection.
     */
    private function deleteCollection(CollectionReference $collection, int $batchSize): void
    {
        $documents = $collection->limit($batchSize)->documents();

        while (!$documents->isEmpty()) {
            $batch = $this->firestore->batch();

            foreach ($documents as $document) {
                $batch->delete($document->reference());
            }

            $batch->commit();
            $documents = $collection->limit($batchSize)->documents();
        }
    }

    /**
     * Get Firestore document ID for a cache key.
     */
    private function getDocumentId(string $key): string
    {
        return $this->namespace . ':' . $key;
    }

    /**
     * Get Firestore document ID for a tag.
     */
    private function getTagDocumentId(string $tag): string
    {
        return $this->namespace . ':' . $tag;
    }

    /**
     * Validate cache key according to PSR-6 rules.
     */
    private function validateKey(string $key): void
    {
        if ($key === '') {
            throw new \InvalidArgumentException('Cache key cannot be empty');
        }

        if (preg_match('/[{}()\\/\\\\@:]/', $key)) {
            throw new \InvalidArgumentException(
                sprintf('Cache key "%s" contains reserved characters {}()/\@:', $key)
            );
        }
    }
}
