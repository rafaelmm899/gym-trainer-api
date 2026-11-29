<?php

use App\Enums\Routine\RoutineStatus;
use App\Exceptions\Profile\ProfileIncompleteException;
use App\Models\AthleteProfile;
use App\Models\Routine;
use App\Models\User;
use App\Services\Routine\RoutineActivationService;

// manual-routine-spec.md TC-29 (service half)
it('archives only the callers active routine, permanently', function () {
    $user = User::factory()->create();
    $active = Routine::factory()->for($user)->create();
    $foreign = Routine::factory()->create();

    app(RoutineActivationService::class)->archiveCurrentActive($user);

    expect($active->refresh()->status)->toBe(RoutineStatus::Archived)
        ->and($active->archived_at)->not->toBeNull()
        ->and($foreign->refresh()->status)->toBe(RoutineStatus::Active);
});

it('requires a complete athlete profile', function () {
    $user = User::factory()->create();

    expect(fn () => app(RoutineActivationService::class)->ensureOnboardingComplete($user))
        ->toThrow(ProfileIncompleteException::class);

    $profile = AthleteProfile::factory()->for($user)->create();

    expect(app(RoutineActivationService::class)->ensureOnboardingComplete($user)->is($profile))->toBeTrue();
});
