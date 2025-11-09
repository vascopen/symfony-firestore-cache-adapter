<?php

declare(strict_types=1);

namespace Vasco\FirestoreCache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Cache\CacheItemInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Represents a cache item stored in Firestore.
 *
 * Implements both PSR-6 CacheItemInterface and Symfony's ItemInterface
 * to provide full compatibility with Symfony's cache system.
 */
final class FirestoreCacheItem implements CacheItemInterface, ItemInterface
{
    private mixed $value = null;
    private bool $isHit = false;
    private ?DateTimeImmutable $expiry = null;

    /** @var array<string> */
    private array $tags = [];

    /** @var array<string, mixed> */
    private array $metadata = [];

    public function __construct(
        private readonly string $key
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * {@inheritdoc}
     */
    public function get(): mixed
    {
        return $this->value;
    }

    /**
     * {@inheritdoc}
     */
    public function isHit(): bool
    {
        return $this->isHit;
    }

    /**
     * {@inheritdoc}
     */
    public function set(mixed $value): static
    {
        $this->value = $value;
        $this->isHit = true;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiry = $expiration !== null
            ? DateTimeImmutable::createFromInterface($expiration)
            : null;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function expiresAfter(int|DateInterval|null $time): static
    {
        if ($time === null) {
            $this->expiry = null;
        } elseif ($time instanceof DateInterval) {
            $this->expiry = (new DateTimeImmutable())->add($time);
        } else {
            $this->expiry = new DateTimeImmutable('+' . $time . ' seconds');
        }

        return $this;
    }

    /**
     * Tag the cache item with one or more tags.
     *
     * @param string|array<string> $tags
     */
    public function tag(string|iterable $tags): static
    {
        $tags = is_string($tags) ? [$tags] : $tags;

        foreach ($tags as $tag) {
            if (!is_string($tag) || $tag === '') {
                throw new \InvalidArgumentException('Cache tag must be a non-empty string');
            }

            if (str_contains($tag, ':')) {
                throw new \InvalidArgumentException(
                    'Cache tag cannot contain ":" character (reserved for namespace)'
                );
            }

            $this->tags[] = $tag;
        }

        $this->tags = array_unique($this->tags);

        return $this;
    }

    /**
     * Get all tags associated with this cache item.
     *
     * @return array<string>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    /**
     * Check if the cache item has expired.
     */
    public function isExpired(): bool
    {
        if ($this->expiry === null) {
            return false;
        }

        return $this->expiry <= new DateTimeImmutable();
    }

    /**
     * Get the expiry timestamp.
     */
    public function getExpiry(): ?DateTimeImmutable
    {
        return $this->expiry;
    }

    /**
     * Get expiry timestamp as Unix timestamp for Firestore.
     */
    public function getExpiryTimestamp(): ?int
    {
        return $this->expiry?->getTimestamp();
    }

    /**
     * Set metadata for the cache item.
     *
     * @param array<string, mixed> $metadata
     */
    public function setMetadata(array $metadata): void
    {
        $this->metadata = $metadata;
    }

    /**
     * Get metadata for the cache item.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Internal method to mark item as a cache hit.
     *
     * @internal
     */
    public function markAsHit(): void
    {
        $this->isHit = true;
    }

    /**
     * Internal method to mark item as a cache miss.
     *
     * @internal
     */
    public function markAsMiss(): void
    {
        $this->isHit = false;
    }
}
