<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Http;

use App\Domain\HelpPage\Support\HelpItems;
use App\Domain\HelpPage\Support\SourceHelp;
use App\Domain\Intelligence\Ai\Agent\Actions\RetireKnowledge;
use App\Domain\Intelligence\Ai\Agent\Http\AgentConfigController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentLessonController;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\DraftConflict;
use App\Domain\Intelligence\Ai\Agent\Support\HiddenOrders;
use App\Domain\Knowledge\Actions\SaveAgentProfile;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeHits;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgePhoto;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Knowledge\Support\SitemapReader;
use App\Domain\Knowledge\Support\SitePages;
use App\Domain\Knowledge\Support\SiteSearch;
use App\Domain\Sites\Models\Site;
use App\Support\Net\FirewallBlock;
use App\Support\Net\SafeUrl;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * «Lo que sabe» el agente (M11, Conversaciones → Agente con IA): la ficha del negocio, la biblioteca (preguntas y
 * respuestas, textos, archivos y páginas web, también importadas del sitemap del sitio conectado) y las preguntas
 * sin responder. Ver lo ve quien usa la bandeja; cambiar, quien la administra. Rutas en routes/api/agent.php.
 *
 * Desde la 0.87.0 un PDF o una foto se puede marcar para que el agente se lo mande a los clientes (`SendableFiles`).
 */
final class KnowledgeController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly KnowledgeLimits $limits) {}

    public function show(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        // El estudio lee la ficha del borrador (0.17.0, `?view=draft`); sin eso, la publicada.
        $settings = $request->query('view') === 'draft' ? AgentConfig::draft($ws->id)->settings : AgentSettings::current($ws->id);
        $sources = KnowledgeSource::query()->orderByDesc('created_at')->orderByDesc('id')->get();
        // Las que traen un texto que le da órdenes al agente y nadie ha revisado (0.87.0).
        $ordering = self::ordering($ws->id, $sources->all());
        // Cuáles están en la página de ayuda (0.91.0).
        $help = HelpItems::brief($ws, $sources);

        return response()->json([
            'profile' => self::profile($settings),
            'sources' => $sources->map(fn (KnowledgeSource $s) => self::source($s) + ['hidden_order' => isset($ordering[$s->publicId()]), 'help' => $help[$s->publicId()] ?? null])->values(),
            // Y qué políticas de la ficha.
            'help_profile' => HelpItems::briefPolicies($ws),
            'usage' => $this->limits->usage($ws),
            'gaps_open' => KnowledgeGap::query()->where('status', 'open')->count(),
            'limits' => [
                'file_mb' => (int) config('igr-ai.knowledge.max_file_mb', 10), 'file_types' => (array) config('igr-ai.knowledge.file_types'),
                'web_import_pages' => (int) config('igr-ai.knowledge.web_import_pages', 30), 'profile_words' => KnowledgeLimits::profileWords(),
                // Cuántos archivos puede tener el agente para mandar (0.87.0).
                'sendable' => SendableFiles::MAX,
            ],
            'site_url' => self::site()?->url,
            'can_manage' => Gate::allows('ws.manageInbox'),
            'semantic' => self::semantic($ws->id),
            // Una página que un firewall no dejó leer: con qué IP llegamos, para permitirla (0.85.0).
            'seen_from' => $sources->contains(fn (KnowledgeSource $s): bool => $s->error === 'blocked') ? FirewallBlock::lastSeenFrom() : null,
        ]);
    }

    /**
     * La búsqueda por significado de este espacio de trabajo (0.7.0): `off` (apagada en la plataforma), `ready` (todos
     * los trozos tienen vector), `preparing` (calculando) o `unavailable` (el servicio de ML no responde: busca por
     * palabras). Sin consultar la red: se mira cada 3 s mientras se lee una fuente.
     *
     * @return array{state: string, ready: int, total: int}
     */
    private static function semantic(string $workspaceId): array
    {
        $embedder = app(TextEmbedder::class);
        $total = KnowledgeChunk::query()->where('workspace_id', $workspaceId)->count();
        if (! $embedder->enabled()) {
            return ['state' => 'off', 'ready' => 0, 'total' => $total];
        }
        $ready = KnowledgeChunk::query()->where('workspace_id', $workspaceId)->where('embedding_model', $embedder->model())->whereNotNull('embedding')->count();
        $state = match (true) {
            $ready >= $total => 'ready',
            $embedder->recentlyDown() => 'unavailable',
            default => 'preparing',
        };

        return ['state' => $state, 'ready' => $ready, 'total' => $total];
    }

    public function updateProfile(Request $request, SaveAgentProfile $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            // Borrador (0.17.0): la ficha queda sin publicar hasta «Publicar».
            'draft' => ['sometimes', 'boolean'],
            'scope' => ['nullable', 'string', 'max:500'],
            'profile' => ['present', 'array'],
            'profile.*' => ['nullable', 'string', 'max:30000'],
            // Solo lo que cambió y cómo estaba (0.77.0); `overwrite`: la persona ya eligió dejar lo suyo.
            'base' => ['sometimes', 'array'],
            'base.scope' => ['nullable', 'string'],
            'base.profile' => ['sometimes', 'array'],
            'base.profile.*' => ['nullable', 'string'],
            'overwrite' => ['sometimes', 'boolean'],
        ], ['profile.*.max' => __('Cada parte de la ficha puede tener hasta 30.000 caracteres.')]);
        $draft = (bool) ($data['draft'] ?? false);
        $base = array_key_exists('base', $data) ? ($request->boolean('overwrite') ? [] : (array) $data['base']) : null;
        try {
            $settings = $save->handle($ws, (array) $data['profile'], (string) $request->user()?->getAuthIdentifier(),
                scope: isset($data['scope']) ? (string) $data['scope'] : null, scopeGiven: array_key_exists('scope', $data), draft: $draft, base: $base);
        } catch (DraftConflict $e) {
            return response()->json($e->body() + ['profile' => self::profile(AgentConfig::draft($ws->id)->settings)], 409);
        }
        $published = $draft ? AgentSettings::current($ws->id) : $settings;

        return response()->json(['profile' => self::profile($settings), 'draft' => AgentConfigController::summary($ws->id, $published)]);
    }

    public function sourceDetail(string $source): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = self::find($source);
        $chunks = KnowledgeChunk::query()->where('source_id', $model->id)->orderBy('position')->limit(50)->get(['position', 'heading', 'text', 'tokens']);

        return response()->json([
            'source' => self::source($model, true) + ['hidden_order' => self::ordering($model->workspace_id, [$model]) !== []] + SourceHelp::of($this->current->get(), $model),
            'chunks' => $chunks->map(fn (KnowledgeChunk $c) => ['position' => $c->position, 'heading' => $c->heading, 'text' => mb_substr($c->text, 0, 600), 'tokens' => $c->tokens])->values(),
        ]);
    }

    /** POST agent/knowledge/sources {kind, …, replaces?}: con `replaces` (0.14.0) lo que chocaba o se repetía deja de usarse. */
    public function store(Request $request, SaveKnowledgeSource $save, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $this->validateSource($request, (string) $request->input('kind'), true);
        $replaces = self::replaces($request);
        if (! $this->limits->canAddSources($ws)) {
            throw ValidationException::withMessages(['kind' => self::sourcesLimitMessage($this->limits->maxSources($ws))]);
        }
        $help = SourceHelp::read($request);
        SourceHelp::check($ws, $help, (string) ($data['question'] ?? $data['title'] ?? ''), (string) ($data['body'] ?? ''));
        $file = $request->file('file');
        $user = (string) $request->user()?->getAuthIdentifier();
        try {
            $source = $save->create($ws, (string) $data['kind'], $data, $file instanceof UploadedFile ? $file : null, $user);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $retire->handle($ws, $replaces, $user, [$source->publicId()]);
        SourceHelp::apply($ws, $help, $source->refresh(), $user);

        return response()->json(['source' => self::source($source) + SourceHelp::of($ws, $source)], 201);
    }

    public function update(Request $request, string $source, SaveKnowledgeSource $save, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($source);
        $data = $this->validateSource($request, $model->kind, false, $model);
        $replaces = self::replaces($request);
        $help = SourceHelp::read($request);
        SourceHelp::check($this->current->get(), $help, (string) ($data[$model->kind === 'faq' ? 'question' : 'title'] ?? ($model->kind === 'faq' ? $model->question : $model->title)), (string) ($data['body'] ?? $model->body), $model);
        $file = $request->file('file');
        $user = (string) $request->user()?->getAuthIdentifier();
        try {
            $save->update($model, $data, $file instanceof UploadedFile ? $file : null, $user);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $retire->handle($this->current->get(), $replaces, $user, [$model->publicId()]);
        SourceHelp::apply($this->current->get(), $help, $model->refresh(), $user);

        return response()->json(['source' => self::source($model) + SourceHelp::of($this->current->get(), $model)]);
    }

    public function resync(string $source, SaveKnowledgeSource $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($source);

        return response()->json(['source' => self::source($save->resync($model)->refresh())]);
    }

    public function destroy(string $source, SaveKnowledgeSource $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $save->delete(self::find($source));

        return response()->json(['ok' => true]);
    }

    /**
     * Las páginas de la web del negocio, marcando las que ya están en la biblioteca. Sin `address`, las del sitio principal; con ella,
     * las de otra web o las de un mapa del sitio con otro nombre. Si no hay, dice qué pasó en cada dirección (0.85.0).
     */
    public function webPages(Request $request, SitemapReader $reader): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['address' => ['nullable', 'string', 'max:1000']]);
        $sites = Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->storeFirst()->get();
        $address = trim((string) ($data['address'] ?? ''));
        $address = $address === '' ? (string) $sites->first()?->url : SiteSearch::normalize($address);
        $own = $sites->map(fn (Site $s): array => ['url' => $s->url, 'name' => $s->name])->values();
        if ($address === '') {
            return response()->json(['site_url' => null, 'sites' => [], 'pages' => [], 'more' => false, 'problem' => ['reason' => 'no_site', 'message' => __('knowledge.search.no_site'), 'tried' => [], 'firewall' => null, 'seen_from' => null, 'other' => null]]);
        }
        $problem = SiteSearch::looksRight($address) ? SafeUrl::problem($address, false) : __('knowledge.search.invalid_url');
        if ($problem !== null) {
            throw ValidationException::withMessages(['address' => $problem]);
        }
        $site = $sites->first(fn (Site $s): bool => rtrim($s->url, '/') === rtrim($address, '/'));
        $found = $reader->find($address, $site?->rest_url);
        $existing = KnowledgeSource::query()->where('kind', 'web')->pluck('url')->filter()->map(fn ($u) => rtrim((string) $u, '/'))->flip();

        return response()->json([
            'site_url' => $found->site,
            'sites' => $own,
            'pages' => array_map(fn (array $p) => $p + ['imported' => $existing->has(rtrim($p['url'], '/'))], $found->pages),
            'more' => $found->more,
            'problem' => self::searchProblem($found),
        ]);
    }

    /** @return array{reason: string, message: string, tried: list<array{url: string, result: string}>, firewall: string|null, seen_from: string|null, other: string|null}|null */
    private static function searchProblem(SitePages $found): ?array
    {
        if ($found->pages !== []) {
            return null;
        }
        $problem = $found->problem();
        $reason = $problem['reason'] ?? 'not_found';
        $firewall = $reason === 'blocked' ? $problem['detail'] ?? null : null;
        $say = fn (string $key, ?array $a): string => __($key, ['host' => $found->host(), 'status' => (string) ($a['status'] ?? ''), 'other' => (string) ($a['detail'] ?? '')]);

        return [
            'reason' => $reason,
            'message' => $firewall === null ? $say('knowledge.search.'.$reason, $problem) : __('knowledge.search.blocked_by', ['firewall' => ucfirst($firewall), 'host' => $found->host()]),
            'tried' => array_map(fn (array $a): array => ['url' => $a['url'], 'result' => $say('knowledge.tried.'.$a['reason'], $a)], $found->tried),
            // Qué firewall fue y con qué IP llegamos, y la otra web que nombra su mapa.
            'firewall' => $firewall,
            'seen_from' => $reason === 'blocked' ? $found->seenFrom : null,
            'other' => $reason === 'other_domain' ? $problem['detail'] ?? null : null,
        ];
    }

    public function importWeb(Request $request, SaveKnowledgeSource $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $max = (int) config('igr-ai.knowledge.web_import_pages', 30);
        $data = $request->validate([
            'pages' => ['required', 'array', 'min:1', 'max:'.$max],
            'pages.*.url' => ['required', 'string', 'max:1000', 'url:http,https'],
            'pages.*.title' => ['nullable', 'string', 'max:200'],
        ]);
        $existing = KnowledgeSource::query()->where('kind', 'web')->pluck('url')->filter()->map(fn ($u) => rtrim((string) $u, '/'))->flip();
        $pages = array_values(array_filter($data['pages'], fn (array $p) => ! $existing->has(rtrim($p['url'], '/'))));
        $pages = array_values(array_intersect_key($pages, array_unique(array_map(fn (array $p) => rtrim($p['url'], '/'), $pages))));
        if (! $this->limits->canAddSources($ws, count($pages))) {
            throw ValidationException::withMessages(['pages' => self::sourcesLimitMessage($this->limits->maxSources($ws))]);
        }
        foreach ($pages as $i => $page) {
            if (($problem = SafeUrl::problem($page['url'], false)) !== null) {
                throw ValidationException::withMessages(["pages.{$i}.url" => $problem]);
            }
        }
        $created = [];
        foreach ($pages as $page) {
            $created[] = self::source($save->create($ws, 'web', ['url' => $page['url'], 'title' => $page['title'] ?? null], null, (string) $request->user()?->getAuthIdentifier())->refresh());
        }

        return response()->json(['sources' => $created, 'skipped' => count($data['pages']) - count($pages)], 201);
    }

    public function gaps(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $status = in_array($request->query('status'), ['open', 'answered', 'dismissed'], true) ? (string) $request->query('status') : 'open';
        $gaps = KnowledgeGap::query()->where('status', $status)->orderByDesc('times')->orderByDesc('last_asked_at')->limit(100)->get();

        return response()->json(['data' => $gaps->map(fn (KnowledgeGap $g) => self::gap($g))->values()]);
    }

    public function answerGap(Request $request, string $gap, SaveKnowledgeSource $save, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $model = KnowledgeGap::findByPublicId($gap) ?? abort(404);
        $data = $request->validate(['question' => ['nullable', 'string', 'max:500'], 'answer' => ['required', 'string', 'max:5000']]);
        $replaces = self::replaces($request);
        if (! $this->limits->canAddSources($ws)) {
            throw ValidationException::withMessages(['answer' => self::sourcesLimitMessage($this->limits->maxSources($ws))]);
        }
        $question = trim((string) ($data['question'] ?? '')) ?: $model->question;
        $user = (string) $request->user()?->getAuthIdentifier();
        $source = $save->create($ws, 'faq', ['question' => $question, 'body' => $data['answer'], 'from_chat' => true], null, $user);
        $model->forceFill(['status' => 'answered', 'source_id' => $source->id])->save();
        $retire->handle($ws, $replaces, $user, [$source->publicId()]);

        return response()->json(['gap' => self::gap($model), 'source' => self::source($source->refresh())]);
    }

    public function dismissGap(string $gap): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = KnowledgeGap::findByPublicId($gap) ?? abort(404);
        $model->forceFill(['status' => 'dismissed'])->save();

        return response()->json(['gap' => self::gap($model)]);
    }

    /** @return array<string, mixed> */
    private function validateSource(Request $request, string $kind, bool $creating, ?KnowledgeSource $source = null): array
    {
        $maxKb = KnowledgeLimits::maxFileBytes() / 1024;
        $required = $creating ? 'required' : 'sometimes';
        $rules = ['kind' => [$creating ? 'required' : 'sometimes', Rule::in(KnowledgeSource::KINDS)], 'title' => ['nullable', 'string', 'max:200']];
        $rules += match ($kind) {
            'faq' => ['question' => [$required, 'string', 'max:500'], 'body' => [$required, 'string', 'max:5000']],
            'text' => ['body' => [$required, 'string', 'max:200000']],
            'file' => ['file' => [$required, 'file', 'max:'.$maxKb, 'extensions:'.implode(',', (array) config('igr-ai.knowledge.file_types'))],
                'body' => ['nullable', 'string', 'max:'.KnowledgePhoto::MAX_ABOUT]],
            'web' => ['url' => [$required, 'string', 'max:1000', 'url:http,https']],
            default => [],
        };
        $rules += ['sendable' => ['sometimes', 'boolean'], 'send_when' => ['nullable', 'string', 'max:200'], 'send_name' => ['nullable', 'string', 'max:80']];
        $data = $request->validate($rules, [
            'file.max' => __('El archivo pesa más de :mb MB. Pártelo o súbelo en PDF sin imágenes.', ['mb' => (int) config('igr-ai.knowledge.max_file_mb', 10)]),
            'file.extensions' => __('Sube un PDF, un Word (.docx), un texto (.txt o .md) o una foto (JPG, PNG o WebP).'),
            'send_when.max' => __('Dilo en menos de 200 letras: cuándo mandarlo, no qué dice.'),
            'send_name.max' => __('El nombre puede tener hasta 80 letras.'),
        ]);
        if ($kind === 'web' && isset($data['url']) && ($problem = SafeUrl::problem((string) $data['url'], false)) !== null) {
            throw ValidationException::withMessages(['url' => $problem]);
        }
        $file = $request->file('file');
        if ($kind === 'file' && $file instanceof UploadedFile && ! self::looksLike($file)) {
            throw ValidationException::withMessages(['file' => __('El archivo no es lo que dice su extensión. Ábrelo y guárdalo de nuevo como PDF o Word.')]);
        }
        $this->checkSending($kind, $data, $file instanceof UploadedFile ? $file : null, $source);

        return $data;
    }

    /**
     * Lo que se le puede mandar a un cliente (0.87.0): un PDF o una foto, hasta `SendableFiles::MAX`. De una foto hay que decir qué
     * trae, porque no se lee sola.
     *
     * @param  array<string, mixed>  $data
     */
    private function checkSending(string $kind, array $data, ?UploadedFile $file, ?KnowledgeSource $source): void
    {
        $extension = $kind !== 'file' ? '' : ($file !== null ? $file->getClientOriginalExtension() : (string) pathinfo((string) $source?->file_name, PATHINFO_EXTENSION));
        if (KnowledgePhoto::is($extension)) {
            // Al cambiar un PDF por una foto no hay nada escrito todavía; al cambiar una foto por otra vale lo que ya decía.
            $about = array_key_exists('body', $data) ? $data['body'] : ($source?->isPhoto() === true ? $source->body : null);
            if (trim((string) $about) === '') {
                throw ValidationException::withMessages(['body' => __('Escribe qué trae la foto: es lo que el agente sabrá de ella.')]);
            }
        }
        if (! (array_key_exists('sendable', $data) ? filter_var($data['sendable'], FILTER_VALIDATE_BOOL) : $source?->sendable === true)) {
            return;
        }
        if (! SendableFiles::accepts($extension)) {
            throw ValidationException::withMessages(['sendable' => __('El agente puede mandar un PDF o una foto. Guarda este archivo como PDF y súbelo otra vez.')]);
        }
        if ($source?->sendable !== true && ! SendableFiles::hasRoom($this->current->id(), $source?->id)) {
            throw ValidationException::withMessages(['sendable' => __('El agente puede tener hasta :max archivos para mandar. Quítale el permiso a uno que ya no uses.', ['max' => SendableFiles::MAX])]);
        }
    }

    /** El contenido corresponde a la extensión (un .pdf empieza con %PDF, un .docx es un zip). */
    private static function looksLike(UploadedFile $file): bool
    {
        $head = (string) @file_get_contents($file->getRealPath() ?: '', false, null, 0, 8);

        return match (strtolower($file->getClientOriginalExtension())) {
            'pdf' => str_starts_with($head, '%PDF'),
            'docx' => str_starts_with($head, "PK\x03\x04"),
            // Una foto se revisa por lo que es, al volver a guardarla (`KnowledgePhoto::read`).
            'jpg', 'jpeg', 'png', 'webp' => true,
            default => ! str_contains($head, "\0"),
        };
    }

    /**
     * Lo que reemplaza lo nuevo (0.14.0, `replaces`): hasta 5 referencias de lo que chocaba o se repetía.
     *
     * @return list<string>
     */
    private static function replaces(Request $request): array
    {
        $data = $request->validate(AgentLessonController::replacesRules());

        return array_values(array_map('strval', (array) ($data['replaces'] ?? [])));
    }

    private static function find(string $publicId): KnowledgeSource
    {
        return KnowledgeSource::findByPublicId($publicId) ?? abort(404);
    }

    private static function site(): ?Site
    {
        return Site::query()->mainSite()->first();
    }

    public static function sourcesLimitMessage(int $max): string
    {
        return __('Llegaste al tope de :max fuentes de tu plan. Borra las que no uses o junta varias en un solo documento.', ['max' => $max]);
    }

    /** @return array<string, mixed> */
    public static function profile(AgentSettings $settings): array
    {
        $raw = (array) ($settings->profile ?? $settings->policies ?? []);
        $sections = [];
        foreach (AgentSettings::PROFILE_KEYS as $key) {
            $sections[$key] = (string) ($raw[$key] ?? '');
        }

        return ['scope' => $settings->scope, 'sections' => $sections, 'words' => $settings->profileWords(), 'max_words' => KnowledgeLimits::profileWords()];
    }

    /** @return array<string, mixed> */
    public static function source(KnowledgeSource $s, bool $full = false): array
    {
        $fits = SendableFiles::fits($s);
        $error = $s->error !== null ? (string) __('knowledge.errors.'.$s->error) : null;

        return [
            'id' => $s->publicId(), 'kind' => $s->kind, 'title' => $s->title, 'status' => $s->status,
            // Un PDF escaneado no se puede leer, pero sí mandar (0.87.0).
            'error' => $s->error, 'error_message' => $error !== null && $s->sendable && $s->error !== 'file_missing' ? $error.' '.__('knowledge.still_sent') : $error,
            'url' => $s->url, 'file_name' => $s->file_name, 'bytes' => $s->bytes,
            'question' => $s->kind === 'faq' ? $s->question : null,
            'body' => $s->kind === 'faq' || $s->isPhoto() || ($full && $s->kind === 'text') ? $s->body : null,
            'chunks' => $s->chunks_count, 'words' => $s->words, 'synced_at' => $s->synced_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(), 'can_resync' => $s->canResync(),
            // Archivos que manda el agente (0.87.0): si se puede marcar, si lo está, cuándo, con qué nombre le llega al cliente y qué abre.
            'photo' => $s->isPhoto(), 'can_send' => $fits, 'sendable' => $s->sendable, 'send_when' => $s->send_when, 'send_name' => $s->send_name,
            'sent_as' => $fits ? SendableFiles::name($s) : null, 'sent_url' => SendableFiles::linkOf($s),
        ];
    }

    /**
     * @param  array<int, KnowledgeSource>  $sources
     * @return array<string, true> por `kns_…`
     */
    private static function ordering(string $workspaceId, array $sources): array
    {
        $foreign = array_filter($sources, fn (KnowledgeSource $s) => in_array($s->kind, KnowledgeHits::FOREIGN, true));

        return HiddenOrders::waiting($workspaceId, array_values(array_map(fn (KnowledgeSource $s) => ['type' => $s->kind === 'web' ? 'page' : 'file', 'ref' => $s->publicId()], $foreign)));
    }

    /** @return array<string, mixed> */
    private static function gap(KnowledgeGap $g): array
    {
        return [
            'id' => $g->publicId(), 'question' => $g->question, 'times' => $g->times, 'last_asked_at' => $g->last_asked_at->toIso8601String(),
            'status' => $g->status, 'source_id' => $g->source_id !== null ? KnowledgeSource::ID_PREFIX.'_'.$g->source_id : null,
        ];
    }
}
