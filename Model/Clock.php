<?php

namespace Kanboard\Plugin\Primer\Model;

use Closure;

final class Clock
{
    private readonly Closure $now;

    /** @param callable(): int $now */
    public function __construct(callable $now)
    {
        $this->now = Closure::fromCallable($now);
    }

    public function __invoke(): int
    {
        return ($this->now)();
    }
}
