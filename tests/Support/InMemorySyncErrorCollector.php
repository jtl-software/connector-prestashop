<?php

declare(strict_types=1);

namespace Tests\Support;

use Jtl\Connector\Core\SyncError\SyncErrorCollectorInterface;
use Jtl\Connector\Core\SyncError\SyncErrorEntry;

/**
 * Keeps the collected sync errors in memory, like the core's SqliteSyncErrorCollector keeps them for a sync.
 */
final class InMemorySyncErrorCollector implements SyncErrorCollectorInterface
{
    /** @var SyncErrorEntry[] */
    private array $entries = [];

    public function setScope(string $scope): void
    {
    }

    public function collect(string $controller, string $action, string $entityId, \Throwable $error): void
    {
        $this->entries[] = new SyncErrorEntry($controller, $action, $entityId, $error->getMessage(), '2026-01-01 00:00:00');
    }

    /**
     * @return SyncErrorEntry[]
     */
    public function getAll(): array
    {
        return $this->entries;
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function hasErrors(): bool
    {
        return $this->entries !== [];
    }
}
