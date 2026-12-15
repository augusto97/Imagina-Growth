<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El feed de reseñas para Google Shopping (0.56.0, modulos.md M15): una URL pública por espacio de trabajo
 * (`/feeds/google-reviews/{token}.xml`) que Merchant Center descarga con «búsqueda programada». El token es aleatorio,
 * se crea al encender la opción, se puede rotar (la URL de antes deja de servir) y apagar (404). Vive en
 * `workspaces.settings.reviews.google_feed` = `{enabled, token}`; `ReviewSettings::save` lo conserva.
 *
 * El XML lo escribe `GoogleReviewsFeedXml` (esquema 2.4 de Google). Solo lleva reseñas publicadas de productos activos,
 * con el autor como se muestra en la tienda («Ana R.»), sin correos ni teléfonos (cumplimiento.md §10.6).
 */
final class GoogleReviewsFeed
{
    public const TOKEN_PATTERN = 'grf_[a-f0-9]{40}';

    /** Google muestra las estrellas de un comercio desde 50 reseñas (Merchant Center, «Product Ratings»). */
    public const MIN_FOR_STARS = 50;

    /** La respuesta se puede guardar en caché pública una hora (Google la descarga como mucho a diario). */
    public const CACHE_SECONDS = 3600;

    private const RESOLVE_CACHE_SECONDS = 300;

    /** @return array{enabled: bool, token: string|null} */
    public static function state(Workspace $workspace): array
    {
        $stored = $workspace->setting('reviews.google_feed', []);
        $stored = is_array($stored) ? $stored : [];
        $token = is_string($stored['token'] ?? null) && preg_match('/^'.self::TOKEN_PATTERN.'$/', $stored['token']) === 1 ? $stored['token'] : null;

        return ['enabled' => $token !== null && (bool) ($stored['enabled'] ?? false), 'token' => $token];
    }

    /**
     * Enciende el feed; crea el token la primera vez (encender de nuevo conserva la URL de antes).
     *
     * @return array{enabled: bool, token: string|null}
     */
    public static function enable(Workspace $workspace): array
    {
        return self::write($workspace, fn (array $s) => ['enabled' => true, 'token' => $s['token'] ?? self::newToken()]);
    }

    /** @return array{enabled: bool, token: string|null} */
    public static function disable(Workspace $workspace): array
    {
        return self::write($workspace, fn (array $s) => ['enabled' => false, 'token' => $s['token']]);
    }

    /**
     * Un token nuevo: la URL de antes responde 404 desde ya.
     *
     * @return array{enabled: bool, token: string|null}
     */
    public static function rotate(Workspace $workspace): array
    {
        return self::write($workspace, fn (array $s) => ['enabled' => $s['enabled'], 'token' => self::newToken()]);
    }

    public static function url(string $token): string
    {
        return ReviewToken::base().'/feeds/google-reviews/'.$token.'.xml';
    }

    /**
     * El espacio de trabajo de un token, solo si el feed está encendido y el negocio no está cerrado. El mapa del token
     * al espacio de trabajo va en caché unos minutos, pero el token se vuelve a comparar con los ajustes en cada petición:
     * uno rotado o apagado deja de servir enseguida.
     */
    public static function resolve(string $token): ?Workspace
    {
        if (preg_match('/^'.self::TOKEN_PATTERN.'$/', $token) !== 1) {
            return null;
        }
        // Solo se guarda lo que existe: un token inventado no llena la caché.
        $key = 'igr:reviews:gfeed:'.hash('sha256', $token);
        $id = Cache::get($key);
        if (! is_string($id) || $id === '') {
            $id = Workspace::query()->where('settings->reviews->google_feed->token', $token)->value('id');
            if (is_string($id) && $id !== '') {
                Cache::put($key, $id, self::RESOLVE_CACHE_SECONDS);
            }
        }
        $workspace = is_string($id) && $id !== '' ? Workspace::query()->find($id) : null;
        if ($workspace === null || WorkspaceClosure::isClosed($workspace)) {
            return null;
        }
        $state = self::state($workspace);

        return $state['enabled'] && $state['token'] !== null && hash_equals($state['token'], $token) ? $workspace : null;
    }

    /**
     * Para la pantalla: cuántas reseñas publicadas de productos activos irían en el feed, de cuántos productos y cuántos
     * de esos tienen GTIN (sin GTIN Google empareja peor).
     *
     * @return array{reviews: int, products: int, with_gtin: int}
     */
    public static function stats(string $workspaceId): array
    {
        $row = GoogleReviewsFeedXml::base($workspaceId)
            ->selectRaw('COUNT(*) AS reviews, COUNT(DISTINCT p.id) AS products, COUNT(DISTINCT CASE WHEN p.gtin IS NOT NULL THEN p.id END) AS with_gtin')
            ->first();

        return [
            'reviews' => (int) ($row->reviews ?? 0),
            'products' => (int) ($row->products ?? 0),
            'with_gtin' => (int) ($row->with_gtin ?? 0),
        ];
    }

    /**
     * @param  callable(array{enabled: bool, token: string|null}): array{enabled: bool, token: string|null}  $change
     * @return array{enabled: bool, token: string|null}
     */
    private static function write(Workspace $workspace, callable $change): array
    {
        return DB::transaction(function () use ($workspace, $change): array {
            /** @var Workspace $locked */
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $next = $change(self::state($locked));
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $reviews = is_array($settings['reviews'] ?? null) ? $settings['reviews'] : [];
            $reviews['google_feed'] = $next;
            $settings['reviews'] = $reviews;
            $locked->forceFill(['settings' => $settings])->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);

            return self::state($locked);
        });
    }

    private static function newToken(): string
    {
        return 'grf_'.bin2hex(random_bytes(20));
    }
}
