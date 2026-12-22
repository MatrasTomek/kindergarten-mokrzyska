<?php
declare(strict_types=1);

namespace Tests;

use App\Support\Clock;

/** Zegar, który przy pierwszym odczycie wykonuje $hook: test wchodzi w środek operacji (wyścig bez wątków). */
final class HookClock implements Clock
{
    private bool $done = false;

    public function __construct(private readonly Clock $inner, private readonly \Closure $hook)
    {
    }

    public function now(): \DateTimeImmutable
    {
        if (!$this->done) {
            $this->done = true;
            ($this->hook)();
        }
        return $this->inner->now();
    }
}
