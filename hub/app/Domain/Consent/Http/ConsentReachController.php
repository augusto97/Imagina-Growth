<?php

declare(strict_types=1);

namespace App\Domain\Consent\Http;

use App\Domain\Consent\Queries\ConsentReach;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11): solo cifras, sin datos de personas. */
final class ConsentReachController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ConsentReach $reach) {}

    /** GET /api/w/{workspace}/consent/reach */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');

        return response()->json($this->reach->handle($this->current->get()));
    }
}
