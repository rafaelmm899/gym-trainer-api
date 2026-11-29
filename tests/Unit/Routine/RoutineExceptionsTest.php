<?php

use App\Exceptions\DomainException;
use App\Exceptions\Routine\DayExerciseNotInDayException;
use App\Exceptions\Routine\DuplicateDayExerciseException;
use App\Exceptions\Routine\RoutineArchivedException;
use App\Exceptions\Routine\RoutineDaysMismatchException;

// manual-routine-spec.md work plan task 2
it('carries the error code and status the client branches on', function (DomainException $exception, string $code, int $status) {
    expect($exception->errorCode())->toBe($code)
        ->and($exception->statusCode())->toBe($status)
        ->and($exception->getMessage())->not->toBe('');
})->with([
    'archived' => [new RoutineArchivedException, 'ROUTINE_ARCHIVED', 409],
    'days mismatch' => [new RoutineDaysMismatchException, 'ROUTINE_DAYS_MISMATCH', 422],
    'duplicate exercise' => [new DuplicateDayExerciseException, 'DUPLICATE_DAY_EXERCISE', 422],
    'exercise not in day' => [new DayExerciseNotInDayException, 'DAY_EXERCISE_NOT_IN_DAY', 422],
]);
