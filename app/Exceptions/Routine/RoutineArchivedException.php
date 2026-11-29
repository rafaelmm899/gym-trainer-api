<?php

namespace App\Exceptions\Routine;

use App\Exceptions\DomainException;

/**
 * The routine is `archived`: permanently read-only, so it cannot be edited.
 * HTTP 409 — the request is well-formed and the routine is owned; its state
 * forbids the write.
 */
final class RoutineArchivedException extends DomainException
{
    protected string $errorCode = 'ROUTINE_ARCHIVED';

    public function __construct()
    {
        parent::__construct('This routine is archived and can no longer be edited.');
    }
}
