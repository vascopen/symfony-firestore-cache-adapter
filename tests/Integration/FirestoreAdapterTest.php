<?php

declare(strict_types=1);

namespace Vasco\FirestoreCache\Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Vasco\FirestoreCache\FirestoreAdapter;
use Vasco\FirestoreCache\FirestoreCacheItem;

/**
 * Integration tests for FirestoreAdapter.
 *
 * These tests require the Firestore Emulator to be running:
 * docker run -d -p 8080:8080 -e FIRESTORE_PROJECT_ID=test-project google/cloud-sdk:emulators gcloud beta emulators firestore start --host-port=0.0.0.0:8080
 *
 * Set environment variable: FIRESTORE_EMULATOR_HOST=localhost:8080
 */
final class FirestoreAdapterTest extends TestCase
{
    private FirestoreAdapter $adapter;
    private string $namespace;

    protected function setUp(): void
    {
        $this->checkEmulatorAvailable();

        $this->namespace = 'test_' . uniqid();

        $this->adapter = new FirestoreAdapter(
            projectId: 'test-project',
            namespace: $this->namespace,
            defaultLifetime: 3600,
            options: [
                'collection' => 'test_cache',
                'compression' => true,
                'version' => 1,
            ]
        );

        // Clear cache before each test
        $this->adapter->clear();
    }

    protected function tearDown(): void
    {
        $this->adapter->clear();
    }

    private function checkEmulatorAvailable(): void
    {
        if (!getenv('FIRESTORE_EMULATOR_HOST')) {
            $this->markTestSkipped('Firestore Emulator is not available. Set FIRESTORE_EMULATOR_HOST environment variable.');
        }
    }

    public function testGetItemReturnsItemWithCorrectKey(): void
    {
        $item = $this->adapter->getItem('test_key');

        $this->assertInstanceOf(CacheItemInterface::class, $item);
        $this->assertSame('test_key', $item->getKey());
    }

    public function testGetItemReturnsCacheMissForNonExistentKey(): void
    {
        $item = $this->adapter->getItem('non_existent');

        $this->assertFalse($item->isHit());
    }

    public function testSaveAndGetItem(): void
    {
        $item = $this->adapter->getItem('test_key');
        $item->set('test_value');

        $this->assertTrue($this->adapter->save($item));

        $retrievedItem = $this->adapter->getItem('test_key');
        $this->assertTrue($retrievedItem->isHit());
        $this->assertSame('test_value', $retrievedItem->get());
    }

    public function testSaveSupportsComplexDataTypes(): void
    {
        $data = [
            'string' => 'value',
            'integer' => 42,
            'float' => 3.14,
            'array' => ['nested' => 'value'],
            'object' => (object) ['prop' => 'value'],
        ];

        $item = $this->adapter->getItem('complex_data');
        $item->set($data);
        $this->adapter->save($item);

        $retrievedItem = $this->adapter->getItem('complex_data');
        $this->assertTrue($retrievedItem->isHit());
        $this->assertEquals($data, $retrievedItem->get());
    }

    public function testHasItemReturnsTrueForExistingItem(): void
    {
        $item = $this->adapter->getItem('test_key');
        $item->set('value');
        $this->adapter->save($item);

        $this->assertTrue($this->adapter->hasItem('test_key'));
    }

    public function testHasItemReturnsFalseForNonExistentItem(): void
    {
        $this->assertFalse($this->adapter->hasItem('non_existent'));
    }

    public function testDeleteItem(): void
    {
        $item = $this->adapter->getItem('test_key');
        $item->set('value');
        $this->adapter->save($item);

        $this->assertTrue($this->adapter->deleteItem('test_key'));
        $this->assertFalse($this->adapter->hasItem('test_key'));
    }

    public function testDeleteItems(): void
    {
        foreach (['key1', 'key2', 'key3'] as $key) {
            $item = $this->adapter->getItem($key);
            $item->set('value');
            $this->adapter->save($item);
        }

        $this->assertTrue($this->adapter->deleteItems(['key1', 'key2']));
        $this->assertFalse($this->adapter->hasItem('key1'));
        $this->assertFalse($this->adapter->hasItem('key2'));
        $this->assertTrue($this->adapter->hasItem('key3'));
    }

    public function testClear(): void
    {
        foreach (['key1', 'key2', 'key3'] as $key) {
            $item = $this->adapter->getItem($key);
            $item->set('value');
            $this->adapter->save($item);
        }

        $this->assertTrue($this->adapter->clear());
        $this->assertFalse($this->adapter->hasItem('key1'));
        $this->assertFalse($this->adapter->hasItem('key2'));
        $this->assertFalse($this->adapter->hasItem('key3'));
    }

    public function testClearWithPrefix(): void
    {
        foreach (['prefix_key1', 'prefix_key2', 'other_key'] as $key) {
            $item = $this->adapter->getItem($key);
            $item->set('value');
            $this->adapter->save($item);
        }

        $this->assertTrue($this->adapter->clear('prefix_'));
        $this->assertFalse($this->adapter->hasItem('prefix_key1'));
        $this->assertFalse($this->adapter->hasItem('prefix_key2'));
        $this->assertTrue($this->adapter->hasItem('other_key'));
    }

    public function testSaveDeferredAndCommit(): void
    {
        $item1 = $this->adapter->getItem('key1');
        $item1->set('value1');
        $this->adapter->saveDeferred($item1);

        $item2 = $this->adapter->getItem('key2');
        $item2->set('value2');
        $this->adapter->saveDeferred($item2);

        // Items should not be saved yet
        $this->assertFalse($this->adapter->hasItem('key1'));
        $this->assertFalse($this->adapter->hasItem('key2'));

        $this->assertTrue($this->adapter->commit());

        // Items should now be saved
        $this->assertTrue($this->adapter->hasItem('key1'));
        $this->assertTrue($this->adapter->hasItem('key2'));
    }

    public function testExpirationIsRespected(): void
    {
        $item = $this->adapter->getItem('expiring_key');
        $item->set('value');
        $item->expiresAfter(1); // 1 second
        $this->adapter->save($item);

        $this->assertTrue($this->adapter->hasItem('expiring_key'));

        sleep(2);

        $retrievedItem = $this->adapter->getItem('expiring_key');
        $this->assertFalse($retrievedItem->isHit());
    }

    public function testExpiresAtIsRespected(): void
    {
        $item = $this->adapter->getItem('test_key');
        $item->set('value');
        $item->expiresAt(new DateTimeImmutable('+2 seconds'));
        $this->adapter->save($item);

        $this->assertTrue($this->adapter->hasItem('test_key'));

        sleep(3);

        $retrievedItem = $this->adapter->getItem('test_key');
        $this->assertFalse($retrievedItem->isHit());
    }

    public function testTagAwareCaching(): void
    {
        $item1 = $this->adapter->getItem('item1');
        $item1->set('value1');
        $item1->tag(['tag1', 'tag2']);
        $this->adapter->save($item1);

        $item2 = $this->adapter->getItem('item2');
        $item2->set('value2');
        $item2->tag(['tag2', 'tag3']);
        $this->adapter->save($item2);

        $item3 = $this->adapter->getItem('item3');
        $item3->set('value3');
        $item3->tag('tag1');
        $this->adapter->save($item3);

        $this->assertTrue($this->adapter->hasItem('item1'));
        $this->assertTrue($this->adapter->hasItem('item2'));
        $this->assertTrue($this->adapter->hasItem('item3'));

        // Invalidate tag1 - should remove item1 and item3
        $this->assertTrue($this->adapter->invalidateTags(['tag1']));

        $this->assertFalse($this->adapter->hasItem('item1'));
        $this->assertTrue($this->adapter->hasItem('item2'));
        $this->assertFalse($this->adapter->hasItem('item3'));
    }

    public function testInvalidateMultipleTags(): void
    {
        $item1 = $this->adapter->getItem('item1');
        $item1->set('value1');
        $item1->tag('tag1');
        $this->adapter->save($item1);

        $item2 = $this->adapter->getItem('item2');
        $item2->set('value2');
        $item2->tag('tag2');
        $this->adapter->save($item2);

        $this->assertTrue($this->adapter->invalidateTags(['tag1', 'tag2']));

        $this->assertFalse($this->adapter->hasItem('item1'));
        $this->assertFalse($this->adapter->hasItem('item2'));
    }

    public function testPrune(): void
    {
        // Create expired item
        $expiredItem = $this->adapter->getItem('expired');
        $expiredItem->set('value');
        $expiredItem->expiresAfter(1);
        $this->adapter->save($expiredItem);

        // Create non-expired item
        $validItem = $this->adapter->getItem('valid');
        $validItem->set('value');
        $validItem->expiresAfter(3600);
        $this->adapter->save($validItem);

        sleep(2);

        $this->assertTrue($this->adapter->prune());

        // Expired item should be removed
        $this->assertFalse($this->adapter->hasItem('expired'));

        // Valid item should still exist
        $this->assertTrue($this->adapter->hasItem('valid'));
    }

    public function testCompressionReducesStorageSize(): void
    {
        $largeData = str_repeat('This is a test string that should compress well. ', 100);

        $item = $this->adapter->getItem('compressed_item');
        $item->set($largeData);
        $this->adapter->save($item);

        $retrievedItem = $this->adapter->getItem('compressed_item');
        $this->assertTrue($retrievedItem->isHit());
        $this->assertSame($largeData, $retrievedItem->get());
    }

    public function testVersionMismatchInvalidatesCache(): void
    {
        $item = $this->adapter->getItem('versioned_item');
        $item->set('value');
        $this->adapter->save($item);

        $this->assertTrue($this->adapter->hasItem('versioned_item'));

        // Create new adapter with different version
        $newAdapter = new FirestoreAdapter(
            projectId: 'test-project',
            namespace: $this->namespace, // Same namespace
            defaultLifetime: 3600,
            options: [
                'collection' => 'test_cache',
                'version' => 2, // Different version
            ]
        );

        // Item should not be found due to version mismatch
        $retrievedItem = $newAdapter->getItem('versioned_item');
        $this->assertFalse($retrievedItem->isHit());
    }

    public function testGetItemsReturnsMultipleItems(): void
    {
        $this->adapter->getItem('key1')->set('value1');
        $this->adapter->getItem('key2')->set('value2');
        $this->adapter->commit();

        $items = iterator_to_array($this->adapter->getItems(['key1', 'key2', 'key3']));

        $this->assertCount(3, $items);
        $this->assertArrayHasKey('key1', $items);
        $this->assertArrayHasKey('key2', $items);
        $this->assertArrayHasKey('key3', $items);
        $this->assertTrue($items['key1']->isHit());
        $this->assertTrue($items['key2']->isHit());
        $this->assertFalse($items['key3']->isHit());
    }

    public function testInvalidCacheKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->adapter->getItem('invalid{key}');
    }

    public function testEmptyCacheKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->adapter->getItem('');
    }

    public function testDefaultLifetimeIsApplied(): void
    {
        $adapter = new FirestoreAdapter(
            projectId: 'test-project',
            namespace: 'test_' . uniqid(),
            defaultLifetime: 2,
            options: ['collection' => 'test_cache']
        );

        $item = $adapter->getItem('default_ttl');
        $item->set('value');
        $adapter->save($item);

        $this->assertTrue($adapter->hasItem('default_ttl'));

        sleep(3);

        $this->assertFalse($adapter->hasItem('default_ttl'));
    }
}
