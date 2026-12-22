<?php
declare(strict_types=1);

namespace Tests;

use App\Support\Clock;

/** Zegar, który przy odczycie nr $onCall wykonuje $hook: test wchodzi w środek operacji (wyścig bez wątków). */
final class HookClock implements Clock
{
    private int $calls = 0;

    public function __construct(private readonly Clock $inner, private readonly \Closure $hook, private readonly int $onCall = 1)
    {
    }

    public function now(): \DateTimeImmutable
    {
        if (++$this->calls === $this->onCall) {
            ($this->hook)();
        }
        return $this->inner->now();
    }
}
