<?php

declare(strict_types=1);

namespace Vasco\FirestoreCache\Tests\Unit;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vasco\FirestoreCache\FirestoreCacheItem;

final class FirestoreCacheItemTest extends TestCase
{
    public function testGetKeyReturnsCorrectKey(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $this->assertSame('test_key', $item->getKey());
    }

    public function testIsHitReturnsFalseByDefault(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $this->assertFalse($item->isHit());
    }

    public function testSetValueMarksItemAsHit(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->set('test_value');

        $this->assertTrue($item->isHit());
        $this->assertSame('test_value', $item->get());
    }

    public function testSetSupportsAllValueTypes(): void
    {
        $item = new FirestoreCacheItem('test_key');

        // String
        $item->set('string');
        $this->assertSame('string', $item->get());

        // Integer
        $item->set(42);
        $this->assertSame(42, $item->get());

        // Array
        $item->set(['key' => 'value']);
        $this->assertSame(['key' => 'value'], $item->get());

        // Object
        $obj = new \stdClass();
        $obj->prop = 'value';
        $item->set($obj);
        $this->assertEquals($obj, $item->get());

        // Null
        $item->set(null);
        $this->assertNull($item->get());
    }

    public function testExpiresAtSetsCorrectExpiry(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $expiry = new DateTimeImmutable('+1 hour');

        $item->expiresAt($expiry);

        $this->assertSame($expiry->getTimestamp(), $item->getExpiryTimestamp());
        $this->assertFalse($item->isExpired());
    }

    public function testExpiresAtWithNullClearsExpiry(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->expiresAt(new DateTimeImmutable('+1 hour'));
        $item->expiresAt(null);

        $this->assertNull($item->getExpiry());
        $this->assertNull($item->getExpiryTimestamp());
        $this->assertFalse($item->isExpired());
    }

    public function testExpiresAfterWithInteger(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->expiresAfter(3600);

        $expiry = $item->getExpiry();
        $this->assertNotNull($expiry);
        $this->assertEqualsWithDelta(time() + 3600, $expiry->getTimestamp(), 2);
    }

    public function testExpiresAfterWithDateInterval(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->expiresAfter(new DateInterval('PT1H'));

        $expiry = $item->getExpiry();
        $this->assertNotNull($expiry);
        $this->assertEqualsWithDelta(time() + 3600, $expiry->getTimestamp(), 2);
    }

    public function testExpiresAfterWithNullClearsExpiry(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->expiresAfter(3600);
        $item->expiresAfter(null);

        $this->assertNull($item->getExpiry());
        $this->assertFalse($item->isExpired());
    }

    public function testIsExpiredReturnsTrueForExpiredItem(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->expiresAt(new DateTimeImmutable('-1 hour'));

        $this->assertTrue($item->isExpired());
    }

    public function testIsExpiredReturnsFalseForNonExpiredItem(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->expiresAt(new DateTimeImmutable('+1 hour'));

        $this->assertFalse($item->isExpired());
    }

    public function testIsExpiredReturnsFalseWhenNoExpiry(): void
    {
        $item = new FirestoreCacheItem('test_key');

        $this->assertFalse($item->isExpired());
    }

    public function testTagWithSingleString(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->tag('tag1');

        $this->assertSame(['tag1'], $item->getTags());
    }

    public function testTagWithMultipleStrings(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->tag(['tag1', 'tag2', 'tag3']);

        $this->assertSame(['tag1', 'tag2', 'tag3'], $item->getTags());
    }

    public function testTagRemovesDuplicates(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->tag(['tag1', 'tag2', 'tag1']);

        $this->assertSame(['tag1', 'tag2'], $item->getTags());
    }

    public function testTagThrowsExceptionForEmptyString(): void
    {
        $item = new FirestoreCacheItem('test_key');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache tag must be a non-empty string');

        $item->tag('');
    }

    public function testTagThrowsExceptionForColonCharacter(): void
    {
        $item = new FirestoreCacheItem('test_key');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache tag cannot contain ":" character');

        $item->tag('tag:with:colon');
    }

    public function testMarkAsHitSetsIsHitToTrue(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $this->assertFalse($item->isHit());

        $item->markAsHit();
        $this->assertTrue($item->isHit());
    }

    public function testMarkAsMissSetsIsHitToFalse(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $item->set('value');
        $this->assertTrue($item->isHit());

        $item->markAsMiss();
        $this->assertFalse($item->isHit());
    }

    public function testMetadataCanBeSetAndRetrieved(): void
    {
        $item = new FirestoreCacheItem('test_key');
        $metadata = ['created' => time(), 'version' => 1];

        $item->setMetadata($metadata);
        $this->assertSame($metadata, $item->getMetadata());
    }

    public function testFluentInterface(): void
    {
        $item = new FirestoreCacheItem('test_key');

        $result = $item
            ->set('value')
            ->expiresAfter(3600)
            ->tag(['tag1', 'tag2']);

        $this->assertSame($item, $result);
    }
}
