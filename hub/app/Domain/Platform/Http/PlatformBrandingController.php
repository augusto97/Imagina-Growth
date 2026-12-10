<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\Actions\ReplaceBrandAsset;
use App\Domain\Platform\Actions\ResetPlatformBrand;
use App\Domain\Platform\Actions\SavePlatformBrand;
use App\Domain\Platform\Branding\BrandAssets;
use App\Domain\Platform\Branding\PlatformBrand;
use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Plataforma → Marca (solo superadmin con 2FA, como Ajustes): el nombre, el logo para fondo claro y para fondo oscuro,
 * el ícono, el favicon y los estilos del panel (color, acento, esquinas y tema por defecto). El color se ajusta solo
 * hasta tener AA (BrandPalette) y la respuesta dice si se ajustó y a cuál.
 */
final class PlatformBrandingController
{
    public function __construct(private readonly PlatformBrandStore $store) {}

    /** GET /api/platform/branding */
    public function show(): JsonResponse
    {
        return $this->respond($this->store->current());
    }

    /** PUT /api/platform/branding {name?, primary_color?, accent_color?, radius?, default_theme?} */
    public function update(Request $request, SavePlatformBrand $save): JsonResponse
    {
        $color = ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];
        $data = Validator::make($request->only(SavePlatformBrand::FIELDS), [
            'name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'primary_color' => ['sometimes', ...$color],
            'accent_color' => ['sometimes', ...$color],
            'radius' => ['sometimes', 'required', Rule::in(PlatformBrand::RADII)],
            'default_theme' => ['sometimes', 'required', Rule::in(PlatformBrand::THEMES)],
        ], [
            'primary_color.regex' => __('Escribe el color como #RRGGBB.'),
            'accent_color.regex' => __('Escribe el color como #RRGGBB.'),
        ], [
            'name' => __('el nombre'), 'primary_color' => __('el color principal'), 'accent_color' => __('el color de acento'),
            'radius' => __('las esquinas'), 'default_theme' => __('el tema'),
        ])->validate();

        return $this->respond($save->handle($data, self::userId($request)));
    }

    /** POST /api/platform/branding/assets/{kind} (multipart, `file`) */
    public function upload(Request $request, string $kind, ReplaceBrandAsset $replace): JsonResponse
    {
        abort_unless(in_array($kind, PlatformBrand::ASSETS, true), 404);
        $kb = (int) ceil(BrandAssets::MAX_BYTES[$kind] / 1024);
        $request->validate(['file' => ['required', 'file', 'max:'.$kb]], [
            'file.max' => $kb >= 1024 ? __('El archivo pesa más de 1 MB.') : __('El archivo pesa más de 256 KB.'),
        ], ['file' => __('el archivo')]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        try {
            $result = $replace->handle($kind, $file, self::userId($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
        }

        return $this->respond($result['brand'], $result['warnings']);
    }

    /** DELETE /api/platform/branding/assets/{kind} */
    public function removeAsset(Request $request, string $kind, ReplaceBrandAsset $replace): JsonResponse
    {
        abort_unless(in_array($kind, PlatformBrand::ASSETS, true), 404);

        return $this->respond($replace->handle($kind, null, self::userId($request))['brand']);
    }

    /** POST /api/platform/branding/reset */
    public function reset(Request $request, ResetPlatformBrand $reset): JsonResponse
    {
        return $this->respond($reset->handle(self::userId($request)));
    }

    private static function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user instanceof User ? (string) $user->id : null;
    }

    /** @param list<string> $warnings */
    private function respond(PlatformBrand $brand, array $warnings = []): JsonResponse
    {
        // `runtime`: lo que la SPA pone en `window.igrRuntime.brand.platform` para verse al instante, sin recargar.
        return response()->json(['branding' => $brand->toArray(), 'runtime' => $brand->runtime(), 'warnings' => $warnings]);
    }
}
