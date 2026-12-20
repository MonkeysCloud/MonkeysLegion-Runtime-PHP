<?php

declare(strict_types=1);

namespace MonkeysLegion\Runtime;

use InvalidArgumentException;

final readonly class WorkerLimits
{
    public function __construct(
        public int $maxRequests = 0,
        public int $maxMemoryBytes = 0,
    ) {
        if ($maxRequests < 0 || $maxMemoryBytes < 0) {
            throw new InvalidArgumentException('Worker limits must be non-negative (zero disables a limit).');
        }
    }

    /** @internal Call after emitting a response and releasing per-request references. */
    public function shouldRecycle(int $completedRequests): bool
    {
        if ($this->maxRequests > 0 && $completedRequests >= $this->maxRequests) {
            return true;
        }

        if ($this->maxMemoryBytes === 0) {
            return false;
        }

        gc_collect_cycles();

        return memory_get_usage(true) >= $this->maxMemoryBytes;
    }
}
