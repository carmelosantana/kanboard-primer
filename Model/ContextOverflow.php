<?php

namespace Kanboard\Plugin\Primer\Model;

use RuntimeException;

final class ContextOverflow extends RuntimeException
{
    public function __construct(public readonly array $data)
    {
        parent::__construct('context_overflow');
    }
}
