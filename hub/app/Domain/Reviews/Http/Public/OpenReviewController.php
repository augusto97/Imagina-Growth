<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Http\Public;

use App\Domain\Reviews\Actions\SubmitOpenReview;
use App\Domain\Reviews\Support\ReviewMediaStore;
use App\Domain\Reviews\Support\ReviewPageBrand;
use App\Domain\Reviews\Support\ReviewSettings;
use App\Domain\Reviews\Support\ReviewToken;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Http\SiteResolver;
use App\Support\Net\ClientIp;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Escribir reseña» (0.34.0, revisión de módulos W10, api-connector.md §8.3): `/r/escribir/{clave}?p={producto}` es el
 * formulario público con la marca del negocio para que cualquiera opine de un producto de la tienda (o de la tienda,
 * sin `p`). El botón lo pinta el widget de reseñas con `write_url`. Sin sesión ni CSRF (no hay nada que robar: no
 * identifica a nadie). Contra el abuso: el formulario se apaga con «Botón Escribir reseña» (`storefront.write`), un
 * campo trampa oculto, una marca de tiempo firmada (un envío en menos de `MIN_SECONDS` o con la marca adulterada da las
 * gracias sin guardar nada), `PER_HOUR` envíos por hora por sitio y red (con hash) y la reseña siempre queda en la cola
 * de moderación (`SubmitOpenReview`).
 */
final class OpenReviewController
{
    /** Por sitio y por red (0.84.0): con el QR y el wifi del local opinan muchas personas desde la misma dirección. */
    public const PER_HOUR = 30;

    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 6 * 3600;

    public function __construct(private readonly SiteResolver $sites, private readonly CurrentWorkspace $current) {}

    /** GET /r/escribir/{clave}?p=88&nota=5 */
    public function show(Request $request, string $publicKey): Response
    {
        $ctx = $this->context($publicKey, $request->query('p'));
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $rating = (int) $request->query('nota', '0');

        return $this->current->run($ctx['workspace'], fn () => $this->form($ctx, [], ['rating' => $rating >= 1 && $rating <= 5 ? $rating : null]));
    }

    /** POST /r/escribir/{clave}?p=88 (multipart) */
    public function store(Request $request, string $publicKey, SubmitOpenReview $submit): Response
    {
        $ctx = $this->context($publicKey, $request->query('p'));
        if ($ctx instanceof Response) {
            return $ctx;
        }

        return $this->current->run($ctx['workspace'], function () use ($ctx, $request, $submit): Response {
            $stamp = self::stampAge($ctx['site'], $request->input('t'));
            // Un robot llena el campo oculto o envía al instante: se le dan las gracias sin guardar nada.
            if (trim((string) $request->input('website', '')) !== '' || $stamp === null || $stamp < self::MIN_SECONDS) {
                return $this->thanksRedirect($ctx);
            }
            if ($stamp > self::MAX_SECONDS) {
                return $this->form($ctx, ['rating' => __('La página llevaba mucho tiempo abierta. Revisa tu reseña y envíala otra vez.')], $request->except('media'), 422);
            }
            $limiter = 'igr-review-open:'.$ctx['site']->id.':'.ClientIp::key($request);
            if (RateLimiter::tooManyAttempts($limiter, self::PER_HOUR)) {
                return $this->form($ctx, ['rating' => __('Ya recibimos varias reseñas desde aquí. Inténtalo más tarde.')], $request->except('media'), 429);
            }
            $cfg = (array) config('igr-reviews.uploads');
            $validator = Validator::make($request->all(), [
                'rating' => ['required', 'integer', 'between:1,5'],
                'title' => ['nullable', 'string', 'max:120'],
                'body' => ['nullable', 'string', 'max:3000'],
                'author_name' => ['required', 'string', 'min:2', 'max:40'],
                'media' => ['nullable', 'array', 'max:'.(int) $cfg['max_files']],
                'media.*' => ['file', 'max:'.max((int) $cfg['image_max_kb'], (int) $cfg['video_max_kb'])],
            ], [], [
                'rating' => __('calificación'), 'title' => __('título'), 'body' => __('comentario'),
                'author_name' => __('nombre'), 'media' => __('fotos o video'),
            ]);
            if ($validator->fails()) {
                return $this->form($ctx, $validator->errors()->toArray(), $request->except('media'), 422);
            }
            // La marca es de un solo uso (0.67.0, B15): cada envío pide abrir el formulario otra vez y esperar.
            if (! Cache::add('igr-review-stamp:'.hash('sha256', (string) $request->input('t')), 1, self::MAX_SECONDS + 120)) {
                return $this->thanksRedirect($ctx);
            }
            RateLimiter::hit($limiter, 3600);
            $files = array_values(array_filter((array) $request->file('media', []), fn ($f) => $f instanceof UploadedFile));
            try {
                $submit->handle(
                    $ctx['workspace'], $ctx['site'], $ctx['product']['id'] === '' ? null : $ctx['product']['id'], (int) $request->input('rating'),
                    self::clean($request->input('title')), self::clean($request->input('body')), (string) self::clean($request->input('author_name')), $files,
                );
            } catch (ValidationException $e) {
                return $this->form($ctx, $e->errors(), $request->except('media'), 422);
            }

            return $this->thanksRedirect($ctx);
        });
    }

    /** GET /r/escribir/{clave}/gracias?p=88 */
    public function thanks(Request $request, string $publicKey): Response
    {
        $ctx = $this->context($publicKey, $request->query('p'));
        if ($ctx instanceof Response) {
            return $ctx;
        }

        return $this->view('reviews.open-thanks', $ctx['workspace'], [
            'back' => self::safeUrl($ctx['product']['url']) ?? self::safeUrl($ctx['site']->url),
        ]);
    }

    /**
     * La marca de tiempo del formulario: `t.nonce.firma`, con la clave de la app y el sitio. El nonce la hace única para
     * gastarla una sola vez (0.67.0, B15).
     */
    public static function stamp(Site $site, ?int $at = null, ?string $nonce = null): string
    {
        $at ??= time();
        $nonce ??= Str::random(12);

        return $at.'.'.$nonce.'.'.substr(hash_hmac('sha256', 'igr-review-open|'.$site->id.'|'.$at.'|'.$nonce, (string) config('app.key')), 0, 24);
    }

    /** Segundos desde que se abrió el formulario, o null si la marca no es válida. */
    public static function stampAge(Site $site, mixed $stamp): ?int
    {
        if (! is_string($stamp)) {
            return null;
        }
        if (preg_match('/^(\d{9,11})\.([A-Za-z0-9]{12})\.([a-f0-9]{24})$/', $stamp, $m) === 1) {
            $valid = hash_equals(self::stamp($site, (int) $m[1], $m[2]), $stamp);
        } elseif (preg_match('/^(\d{9,11})\.([a-f0-9]{24})$/', $stamp, $m) === 1) {
            // La marca de antes de 0.67.0 (sin nonce), para los formularios que quedaron abiertos al actualizar.
            $valid = hash_equals(substr(hash_hmac('sha256', 'igr-review-open|'.$site->id.'|'.$m[1], (string) config('app.key')), 0, 24), $m[2]);
        } else {
            return null;
        }

        return $valid ? max(-1, time() - (int) $m[1]) : null;
    }

    /**
     * @param  array{workspace: Workspace, site: Site, product: array{id: string, name: string, image: string|null, url: string|null}, key: string}  $ctx
     * @param  array<string, array<int, string>|string>  $errors
     * @param  array<string, mixed>  $old
     */
    private function form(array $ctx, array $errors, array $old, int $status = 200): Response
    {
        $p = $ctx['product'];

        return $this->view('reviews.form', $ctx['workspace'], [
            'open' => true,
            'action' => self::url($ctx['key'], $p['id']),
            'stamp' => self::stamp($ctx['site']),
            'firstName' => '',
            'products' => [$p['id'] => ['id' => $p['id'], 'name' => $p['name'], 'image' => $p['image'], 'reviewed' => false]],
            'selected' => $p['id'],
            'rating' => 0,
            'old' => array_filter($old, fn ($v) => $v !== null),
            'author' => is_string($old['author_name'] ?? null) ? $old['author_name'] : '',
            'errors' => array_map(fn ($e) => is_array($e) ? (string) ($e[0] ?? '') : (string) $e, $errors),
            'photos' => ReviewMediaStore::supportsImages(),
            ...ReviewMediaStore::limits(),
            'rewards' => [],
        ], $status);
    }

    /** @param  array{workspace: Workspace, site: Site, product: array{id: string, name: string, image: string|null, url: string|null}, key: string}  $ctx */
    private function thanksRedirect(array $ctx): Response
    {
        $p = $ctx['product']['id'];

        return redirect()->to(ReviewToken::base().'/r/escribir/'.$ctx['key'].'/gracias'.($p !== '' ? '?p='.rawurlencode($p) : ''), 303)
            ->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    /**
     * El sitio activo con «Escribir reseña» encendido y el producto publicado de su catálogo (sin `p`, la tienda).
     *
     * @return array{workspace: Workspace, site: Site, product: array{id: string, name: string, image: string|null, url: string|null}, key: string}|Response
     */
    private function context(string $publicKey, mixed $productId): array|Response
    {
        $resolved = $this->sites->byPublicKey($publicKey);
        $site = $resolved !== null && $resolved[0]->isActive() ? $resolved[0] : null;
        $workspace = $site !== null ? Workspace::query()->find($site->workspace_id) : null;
        if ($site === null || $workspace === null || ! ReviewSettings::for($workspace)['storefront']['write']) {
            return $this->view('reviews.invalid', $workspace, ['expired' => false, 'closed' => true], 404);
        }
        $id = is_string($productId) ? trim($productId) : '';
        if ($id === '') {
            return ['workspace' => $workspace, 'site' => $site, 'key' => $publicKey,
                'product' => ['id' => '', 'name' => __('La tienda en general'), 'image' => null, 'url' => null]];
        }
        $row = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1
            ? DB::table('products')->where('workspace_id', $workspace->id)->where('site_id', $site->id)->where('external_id', $id)
                ->whereNull('deleted_at')->where('status', 'publish')->first(['name', 'image_url', 'permalink'])
            : null;
        if ($row === null) {
            return $this->view('reviews.invalid', $workspace, ['expired' => false, 'closed' => true], 404);
        }

        return ['workspace' => $workspace, 'site' => $site, 'key' => $publicKey, 'product' => [
            'id' => $id,
            'name' => (string) $row->name,
            'image' => self::safeUrl($row->image_url ?? null),
            'url' => is_string($row->permalink ?? null) ? $row->permalink : null,
        ]];
    }

    private static function url(string $key, string $productId): string
    {
        return ReviewToken::base().'/r/escribir/'.$key.($productId !== '' ? '?p='.rawurlencode($productId) : '');
    }

    private static function safeUrl(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /** @param  array<string, mixed>  $data */
    private function view(string $view, ?Workspace $workspace, array $data, int $status = 200): Response
    {
        return response()->view($view, $data + ReviewPageBrand::for($workspace), $status)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
