<?php

namespace App\Services\Routine;

use App\Enums\Routine\RoutineStatus;
use App\Exceptions\Profile\ProfileIncompleteException;
use App\Models\AthleteProfile;
use App\Models\User;

/**
 * The rules shared by every way of creating a routine: onboarding must be
 * done, and the single active routine is archived when another one is born.
 */
final class RoutineActivationService
{
    /**
     * A state precondition, not input shape — hence 409, not 422. Returns the
     * profile so a caller that needs it does not query it a second time.
     */
    public function ensureOnboardingComplete(User $user): AthleteProfile
    {
        $profile = $user->athleteProfile()->first();

        throw_if($profile === null, new ProfileIncompleteException);

        return $profile;
    }

    public function archiveCurrentActive(User $user): void
    {
        $user->routines()
            ->where('status', RoutineStatus::Active)
            ->update([
                'status' => RoutineStatus::Archived->value,
                'archived_at' => now(),
            ]);
    }
}
