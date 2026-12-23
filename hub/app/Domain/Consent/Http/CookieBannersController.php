<?php

declare(strict_types=1);

namespace App\Domain\Consent\Http;

use App\Domain\Consent\Queries\CookieBanners;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** El aviso de cookies de cada sitio y cuánto se mide (0.84.0). Solo cifras. */
final class CookieBannersController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly CookieBanners $banners) {}

    /** GET /api/w/{workspace}/consent/banners */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');

        return response()->json($this->banners->handle($this->current->get()));
    }
}
