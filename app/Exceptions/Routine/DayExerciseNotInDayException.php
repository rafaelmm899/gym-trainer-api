<?php

namespace App\Exceptions\Routine;

use App\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An exercise `id` in an edit does not belong to the day it was sent under.
 */
final class DayExerciseNotInDayException extends DomainException
{
    protected string $errorCode = 'DAY_EXERCISE_NOT_IN_DAY';

    protected int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY;

    public function __construct()
    {
        parent::__construct('One of the exercises does not belong to the day it was sent under.');
    }
}
