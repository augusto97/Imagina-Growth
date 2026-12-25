<?php

declare(strict_types=1);

namespace App\Domain\Consent\Http;

use App\Domain\Consent\Queries\CookieBanners;
use App\Domain\Consent\Support\OwnBanner;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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

    /**
     * PUT /api/w/{workspace}/consent/banners/{site} {own}: nuestro aviso en una web con la línea de código (0.95.0). La web lo muestra en la siguiente
     * lectura de `web.js`, a los pocos minutos.
     */
    public function update(Request $request, string $site, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $own = (bool) $request->validate(['own' => ['required', 'boolean']])['own'];
        $model = Site::query()->listed()->findOrFail(PrefixedId::decode(Site::ID_PREFIX, $site));
        if ($model->install !== SiteCapabilities::SCRIPT) {
            throw ValidationException::withMessages(['own' => __('El aviso de esta web se enciende en su WordPress: Imagina Growth → Datos.')]);
        }
        if ($own !== OwnBanner::on($model)) {
            $model->forceFill(['settings' => array_replace($model->settings ?? [], [OwnBanner::SETTING => $own])])->save();
            $audit->handle('consent.own_banner_changed', $model, ['host' => $model->host, 'enabled' => $own], $model->workspace_id);
        }

        return $this->show();
    }
}
