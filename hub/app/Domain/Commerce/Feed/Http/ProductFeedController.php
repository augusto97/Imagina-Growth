<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Http;

use App\Domain\Commerce\Feed\Actions\ConnectProductFeed;
use App\Domain\Commerce\Feed\Actions\DecideProductFeed;
use App\Domain\Commerce\Feed\Actions\RefreshProductFeed;
use App\Domain\Commerce\Feed\Actions\RemoveProductFeed;
use App\Domain\Commerce\Feed\Actions\UseProductFeed;
use App\Domain\Commerce\Feed\Source\FeedUrl;
use App\Domain\Commerce\Feed\Support\FeedProblemText;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\User;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «Tus productos» en la página de una web (0.95.0, docs/diseno/en-cualquier-web.md §4). Todo pide `manageSites` y contesta cómo quedó. Leer un archivo
 * va en la cola: mientras tanto `task` dice en qué va, y la pantalla vuelve a preguntar.
 */
final class ProductFeedController
{
    /** El tope de una subida en el servidor (`upload_max_filesize`). */
    private const UPLOAD_KB = 20 * 1024;

    /** Archivos que se pueden mirar y veces que se puede tocar «Actualizar ahora», por web y por hora: cada una abre la tienda. */
    private const LOOKS = 40;

    private const REFRESHES = 6;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET /api/w/{workspace}/sites/{site}/product-feed */
    public function show(string $site): JsonResponse
    {
        return $this->present($this->find($site));
    }

    /** POST /api/w/{workspace}/sites/{site}/product-feed {url} o un archivo en `file` — lo lee y muestra lo que trae; el catálogo no cambia. */
    public function store(Request $request, string $site, ConnectProductFeed $connect): JsonResponse
    {
        $model = $this->find($site);
        $request->validate(['url' => ['required_without:file', 'nullable', 'string', 'max:2048'], 'file' => ['sometimes', 'file', 'max:'.self::UPLOAD_KB]], [
            'url.required_without' => __('Pega el enlace de tu archivo de productos.'),
            'file.*' => __('El archivo pesa más de 20 MB. Comprímelo en .zip y súbelo otra vez.'),
        ]);
        $file = $request->file('file');
        $url = $file instanceof UploadedFile ? null : FeedUrl::typed((string) $request->input('url'));
        if (! $file instanceof UploadedFile && $url === null) {
            throw ValidationException::withMessages(['url' => implode('. ', FeedProblemText::of('invalid_url'))]);
        }
        if (($wait = PublicLimit::attempt([['igr-product-feed:look:'.$model->id, self::LOOKS, 3600]])) !== null) {
            return PublicLimit::response($wait);
        }
        $file instanceof UploadedFile ? $connect->file($model, $file, self::user($request)) : $connect->link($model, (string) $url, self::user($request));

        return $this->present($model);
    }

    /** DELETE /api/w/{workspace}/sites/{site}/product-feed/draft — deja de mirar ese archivo. */
    public function discard(string $site, ConnectProductFeed $connect): JsonResponse
    {
        $model = $this->find($site);
        $connect->discard($model);

        return $this->present($model);
    }

    /** PUT /api/w/{workspace}/sites/{site}/product-feed/answers {currency?, decimal?} — lo que se pregunta una vez. */
    public function answer(Request $request, string $site, DecideProductFeed $decide): JsonResponse
    {
        $model = $this->find($site);
        $data = $request->validate(['currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'], 'decimal' => ['sometimes', 'string', 'in:.,\\,'], 'of' => ['sometimes', 'in:draft,feed']]);
        $feed = ($data['of'] ?? 'draft') === 'feed' ? ProductFeed::activeFor($model) : ProductFeed::draftFor($model);

        return $feed !== null && $decide->answer($feed, array_diff_key($data, ['of' => 1]), self::user($request)) ? $this->present($model) : $this->busy($feed);
    }

    /** POST /api/w/{workspace}/sites/{site}/product-feed/use — «Usar estos productos». */
    public function use(string $site, UseProductFeed $use): JsonResponse
    {
        $model = $this->find($site);
        $draft = ProductFeed::draftFor($model);

        return $draft !== null && $use->handle($draft) ? $this->present($model) : $this->busy($draft);
    }

    /** POST /api/w/{workspace}/sites/{site}/product-feed/refresh — «Actualizar ahora». */
    public function refresh(string $site, RefreshProductFeed $refresh): JsonResponse
    {
        $model = $this->find($site);
        $feed = ProductFeed::activeFor($model);
        if ($feed === null || $feed->source !== 'url' || $feed->task !== null) {
            return $this->busy($feed);
        }
        if (($wait = PublicLimit::attempt([['igr-product-feed:refresh:'.$model->id, self::REFRESHES, 3600]])) !== null) {
            return PublicLimit::response($wait, ['message' => __('Ya los actualizaste varias veces. Inténtalo otra vez en :minutes minutos.', ['minutes' => (string) max(1, (int) ceil($wait / 60))])]);
        }

        return $refresh->handle($feed, manual: true) ? $this->present($model) : $this->busy($feed);
    }

    /** POST /api/w/{workspace}/sites/{site}/product-feed/decide {answer: yes|no} — vienen muchos menos o los precios cambiaron de golpe. */
    public function decide(Request $request, string $site, DecideProductFeed $decide): JsonResponse
    {
        $model = $this->find($site);
        $data = $request->validate(['answer' => ['required', 'string', 'in:yes,no']]);
        $feed = ProductFeed::activeFor($model);
        $done = $feed !== null && ($data['answer'] === 'yes' ? $decide->yes($feed, self::user($request)) : $decide->no($feed, self::user($request)));

        return $done ? $this->present($model) : $this->busy($feed);
    }

    /** DELETE /api/w/{workspace}/sites/{site}/product-feed — sus productos salen del catálogo; se puede deshacer una semana. */
    public function destroy(Request $request, string $site, RemoveProductFeed $remove): JsonResponse
    {
        $model = $this->find($site);
        $feed = ProductFeed::activeFor($model);
        if ($feed !== null) {
            $remove->handle($feed, self::user($request));
        }

        return $this->present($model);
    }

    /** POST /api/w/{workspace}/sites/{site}/product-feed/undo */
    public function undo(Request $request, string $site, RemoveProductFeed $remove): JsonResponse
    {
        $model = $this->find($site);
        $feed = ProductFeed::query()->where('site_id', $model->id)->where('status', ProductFeed::REMOVED)->latest('removed_at')->first();

        return $feed !== null && $remove->undo($feed, self::user($request)) ? $this->present($model) : $this->busy(null);
    }

    /** No se pudo porque ya hay algo en curso o porque la pantalla mostraba otra cosa. */
    private function busy(?ProductFeed $feed): JsonResponse
    {
        return response()->json(['message' => $feed?->task !== null ? __('Ya se están actualizando. Espera un momento.') : __('Esto cambió hace un momento. Vuelve a abrir la página.')], 409);
    }

    private function present(Site $site): JsonResponse
    {
        return response()->json(ProductFeedView::for($site, $this->current->get()));
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function find(string $publicId): Site
    {
        Gate::authorize('ws.manageSites');
        $site = Site::findByPublicId($publicId);
        abort_if($site === null || $site->removed_at !== null || ! $site->can(SiteCapabilities::PRODUCT_FEED), 404);

        return $site;
    }
}
