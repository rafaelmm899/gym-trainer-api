<?php

namespace App\Exceptions\Routine;

use App\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The same catalogue exercise appears twice in one day. It may repeat across
 * different days.
 */
final class DuplicateDayExerciseException extends DomainException
{
    protected string $errorCode = 'DUPLICATE_DAY_EXERCISE';

    protected int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY;

    public function __construct()
    {
        parent::__construct('An exercise can appear only once in a day.');
    }
}
