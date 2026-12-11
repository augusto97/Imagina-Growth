<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Http;

use App\Domain\Knowledge\Support\KnowledgeFailure;
use App\Domain\Knowledge\Support\WebFetcher;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Jobs\DetectBrandKitJob;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * El kit de marca del negocio (Configuración → Tu negocio; modulos.md M01, 0.30.0). Leer: quien ve los tableros.
 * Cambiar: quien administra el espacio de trabajo. Lo que se lee de la web solo llena lo vacío (`DetectBrandKit`);
 * aquí la persona lo confirma, lo cambia o lo quita.
 */
final class BrandKitController
{
    private const IMMUTABLE = 'public, max-age=31536000, immutable';

    private const CSP = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox";

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET brand-kit */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(BrandKit::present($this->current->get()));
    }

    /** PUT brand-kit {color: "#RRGGBB"|null} */
    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['color' => ['present', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/']]);
        $color = BrandKit::hex($data['color'] ?? null);
        $workspace = $this->mutate(function (array $kit) use ($color): array {
            if ($color === null) {
                unset($kit['color']);
            } else {
                $kit['color'] = $color;
            }

            return self::reviewed($kit);
        });
        WidgetsCache::bump($workspace->id);
        $audit->handle('workspace.brand_kit_updated', $workspace, ['field' => 'color', 'color' => $color], $workspace->id);

        return response()->json(BrandKit::present($workspace));
    }

    /** POST brand-kit/logo (multipart `logo`) o {from: "detected"} para usar el que se encontró en la web. */
    public function uploadLogo(Request $request, RecordAuditLog $audit, WebFetcher $fetcher): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $request->validate([
            'logo' => ['required_without:from', 'file', 'max:'.(int) (BrandLogo::MAX_BYTES / 1024)],
            'from' => ['required_without:logo', 'string', 'in:detected'],
        ]);
        $workspace = $this->current->get();
        $file = $request->file('logo');
        if ($file instanceof UploadedFile) {
            $bytes = (string) file_get_contents($file->getRealPath());
            $source = 'upload';
        } else {
            $url = BrandKit::present($workspace)['detected']['logo_url'] ?? null;
            if (! is_string($url) || $url === '') {
                throw ValidationException::withMessages(['from' => __('No encontramos un logo en tu web. Súbelo desde tu computador.')]);
            }
            try {
                $bytes = $fetcher->get($url, 'image/png,image/jpeg,image/webp,image/gif;q=0.9,*/*;q=0.1')['body'];
            } catch (KnowledgeFailure) {
                throw ValidationException::withMessages(['from' => __('No pudimos bajar el logo de tu web. Súbelo desde tu computador.')]);
            }
            $source = 'detected';
        }
        $prepared = BrandLogo::prepare($bytes);
        if (! $prepared['ok']) {
            throw ValidationException::withMessages([$source === 'upload' ? 'logo' : 'from' => $prepared['error']]);
        }
        $name = BrandLogo::store($workspace->id, $prepared['png']);
        $previous = null;
        $workspace = $this->mutate(function (array $kit) use ($name, &$previous): array {
            $previous = $kit['logo'] ?? null;
            $kit['logo'] = $name;

            return self::reviewed($kit);
        });
        if (is_string($previous) && $previous !== $name) {
            BrandLogo::delete($previous);
        }
        $audit->handle('workspace.brand_kit_updated', $workspace, ['field' => 'logo', 'source' => $source], $workspace->id);

        return response()->json(BrandKit::present($workspace));
    }

    /** DELETE brand-kit/logo */
    public function deleteLogo(RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $previous = null;
        $workspace = $this->mutate(function (array $kit) use (&$previous): array {
            $previous = $kit['logo'] ?? null;
            unset($kit['logo']);

            return self::reviewed($kit);
        });
        BrandLogo::delete(is_string($previous) ? $previous : null);
        $audit->handle('workspace.brand_kit_updated', $workspace, ['field' => 'logo', 'source' => 'removed'], $workspace->id);

        return response()->json(BrandKit::present($workspace));
    }

    /** POST brand-kit/confirm: «Sí, es mi marca» (lo tomado de la web queda revisado). */
    public function confirm(RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $workspace = $this->mutate(fn (array $kit): array => self::reviewed($kit));
        $audit->handle('workspace.brand_kit_updated', $workspace, ['field' => 'confirmed'], $workspace->id);

        return response()->json(BrandKit::present($workspace));
    }

    /** POST brand-kit/detect: «Volver a leer de mi web» (en la cola; solo llena lo vacío). */
    public function detect(): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $workspace = $this->current->get();
        $site = Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->first();
        if ($site === null || ! is_string($site->url) || $site->url === '') {
            throw ValidationException::withMessages(['site' => __('Conecta tu web para tomar el logo y los colores de ahí.')]);
        }
        $key = 'brand-kit-detect:'.$workspace->id;
        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw ValidationException::withMessages(['site' => __('Ya leímos tu web hace poco. Intenta de nuevo en unos minutos.')]);
        }
        RateLimiter::hit($key, 600);
        $workspace = $this->mutate(function (array $kit): array {
            $detected = is_array($kit['detected'] ?? null) ? $kit['detected'] : ['status' => 'empty'];
            $detected['running'] = true;
            $kit['detected'] = $detected;

            return $kit;
        });
        DetectBrandKitJob::dispatch($workspace->id, $site->id);

        return response()->json(BrandKit::present($workspace->refresh()), 202);
    }

    /** GET /marca/negocio/{archivo} (público, sin sesión): el logo del negocio para los correos, el chat y las páginas. */
    public function logo(string $file): BinaryFileResponse
    {
        abort_unless(BrandLogo::exists($file), 404);

        return response()->file(BrandLogo::path($file), [
            'Content-Type' => 'image/png',
            'Cache-Control' => self::IMMUTABLE,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => self::CSP,
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    /**
     * Cambia el kit dentro de una transacción con el espacio de trabajo bloqueado (la lectura de la web corre en paralelo).
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function mutate(callable $change): Workspace
    {
        $id = $this->current->id();

        return DB::transaction(function () use ($id, $change): Workspace {
            /** @var Workspace $workspace */
            $workspace = Workspace::query()->lockForUpdate()->findOrFail($id);
            $workspace->forceFill(['brand_kit' => $change(BrandKit::raw($workspace))])->save();

            return $workspace;
        });
    }

    /**
     * Lo tomado de la web ya lo vio la persona: no se le vuelve a preguntar.
     *
     * @param  array<string, mixed>  $kit
     * @return array<string, mixed>
     */
    private static function reviewed(array $kit): array
    {
        if (is_array($kit['detected'] ?? null)) {
            $kit['detected']['reviewed'] = true;
        }

        return $kit;
    }
}
