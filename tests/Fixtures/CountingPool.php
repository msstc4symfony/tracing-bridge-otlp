<?php

declare(strict_types=1);

namespace Msstc4Symfony\TracingBridgeOtlp\Test\Fixtures;

use Override;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Counts the lookups of the pool it decorates, as a metrics bundle would. Resettable like the pool it decorates:
 * Symfony 8.2 resets cache pools when the kernel shuts down.
 */
final class CountingPool implements AdapterInterface, ResetInterface
{
    private int $lookups = 0;

    private int $writes = 0;

    public function __construct(
        private readonly AdapterInterface $inner,
    ) {
    }

    public function lookups(): int
    {
        return $this->lookups;
    }

    public function writes(): int
    {
        return $this->writes;
    }

    #[Override]
    public function getItem(mixed $key): CacheItem
    {
        $this->lookups++;

        return $this->inner->getItem($key);
    }

    #[Override]
    public function getItems(array $keys = []): iterable
    {
        $this->lookups++;

        return $this->inner->getItems($keys);
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        $this->lookups++;

        return $this->inner->hasItem($key);
    }

    #[Override]
    public function clear(string $prefix = ''): bool
    {
        return $this->inner->clear($prefix);
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        $this->writes++;

        return $this->inner->deleteItem($key);
    }

    #[Override]
    public function deleteItems(array $keys): bool
    {
        return $this->inner->deleteItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        $this->writes++;

        return $this->inner->save($item);
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->writes++;

        return $this->inner->saveDeferred($item);
    }

    #[Override]
    public function commit(): bool
    {
        return $this->inner->commit();
    }

    #[Override]
    public function reset(): void
    {
        if ($this->inner instanceof ResetInterface) {
            $this->inner->reset();
        }
    }
}
