<?php

namespace Kanboard\Plugin\Primer\Model;

use RuntimeException;

final class RevisionConflict extends RuntimeException
{
    public function __construct(public readonly int $currentRevision)
    {
        parent::__construct('revision_conflict');
    }
}
