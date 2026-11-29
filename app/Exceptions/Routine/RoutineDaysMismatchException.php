<?php

namespace App\Exceptions\Routine;

use App\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An edit must list exactly the days of the routine's active cycle: the day
 * structure is fixed, so a missing day cannot be inferred as "remove it".
 */
final class RoutineDaysMismatchException extends DomainException
{
    protected string $errorCode = 'ROUTINE_DAYS_MISMATCH';

    protected int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY;

    public function __construct()
    {
        parent::__construct('The routine must be sent with exactly the days of its active cycle.');
    }
}
