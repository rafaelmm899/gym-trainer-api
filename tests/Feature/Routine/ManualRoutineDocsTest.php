<?php

use App\Models\User;
use Illuminate\Support\Facades\Gate;

// manual-routine-spec.md TC-31
it('documents both endpoints in the OpenAPI spec', function () {
    Gate::define('viewApiDocs', fn (?User $user = null): bool => true);

    $paths = $this->getJson('/docs/api.json')->assertOk()->json('paths');

    expect($paths)->toHaveKey('/api/v1/routines/manual')
        ->and($paths['/api/v1/routines/manual'])->toHaveKey('post')
        ->and($paths)->toHaveKey('/api/v1/routines/{routine}')
        ->and($paths['/api/v1/routines/{routine}'])->toHaveKeys(['get', 'put']);
});
