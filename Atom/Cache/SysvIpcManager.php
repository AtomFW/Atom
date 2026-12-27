<?php

declare(strict_types=1);

namespace Atom\Cache;

use Time\Duration;

/**
 * Immutable System V IPC Manager Factory.
 */
final readonly class SysvIpcManager
{
    public function __construct(
        private int $baseKey,
        private int $permissions = 0600,
        private int $shmSize = 1_048_576,
        private int|Duration $defaultTtl = 3600,
        private string $namespace = 'sysv-ipc',
    ) {
    }

    public function queue(): SysvQueueManager
    {
        return new SysvQueueManager($this->baseKey, $this->permissions, $this->namespace);
    }

    public function semaphore(): SysvSemaphoreManager
    {
        return new SysvSemaphoreManager($this->baseKey, $this->permissions, $this->namespace);
    }

    public function sharedMemory(): SysvSharedMemoryManager
    {
        return new SysvSharedMemoryManager(
            $this->baseKey,
            $this->permissions,
            $this->shmSize,
            $this->defaultTtl,
            $this->namespace,
        );
    }
}
