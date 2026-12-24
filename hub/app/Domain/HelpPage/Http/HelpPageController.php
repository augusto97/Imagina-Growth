<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Http;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\HelpPage\Actions\PublishHelpItems;
use App\Domain\HelpPage\Support\HelpItem;
use App\Domain\HelpPage\Support\HelpItems;
use App\Domain\HelpPage\Support\HelpLinks;
use App\Domain\HelpPage\Support\HelpMarkdown;
use App\Domain\HelpPage\Support\HelpPagePreview;
use App\Domain\HelpPage\Support\HelpReport;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\HelpPage\Support\HelpTopics;
use App\Domain\HelpPage\Support\SourceHelp;
use App\Domain\Intelligence\Ai\Agent\Actions\RetireKnowledge;
use App\Domain\Intelligence\Ai\Agent\Http\AgentLessonController;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Http\KnowledgeController;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «Página de ayuda» en el agente (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): publicarla, elegir qué se muestra, los temas y lo que la gente buscó y
 * no encontró. La ve quien usa la bandeja; la cambia quien administra el agente. Rutas en routes/api/help-page.php.
 */
final class HelpPageController
{
    /** Cuánto de cada respuesta se lee en la lista. */
    private const LEAD = 200;

    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    public function show(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json($this->state($this->current->get()));
    }

    /** PUT agent/help-page {on?, title?, intro?, index?, topics?} */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $workspace = $this->current->get();
        $data = $request->validate(HelpSettings::rules(), HelpSettings::messages());
        $before = HelpSettings::for($workspace);
        HelpSettings::save($workspace, $data);
        $after = HelpSettings::for($workspace);
        $user = (string) $request->user()?->getAuthIdentifier();
        if ($before['on'] !== $after['on']) {
            $this->audit->handle($after['on'] ? 'agent.help_published' : 'agent.help_unpublished', null, [], $workspace->id, null, $user);
        }
        $changed = array_keys(array_filter($after, fn ($value, string $key): bool => $key !== 'on' && $value !== $before[$key], ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            $this->audit->handle('agent.help_settings', null, ['fields' => $changed], $workspace->id, null, $user);
        }

        return response()->json($this->state($workspace));
    }

    /** Todo lo que se puede mostrar, con lo que parece interno y por qué. */
    public function items(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $workspace = $this->current->get();
        $items = HelpItems::all($workspace);

        return response()->json(['items' => $this->rows($workspace, $items), 'counts' => self::counts($items)]);
    }

    /** Una, con el texto entero: se lee antes de mostrarla. */
    public function item(string $item): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $workspace = $this->current->get();
        $found = HelpItems::find($workspace, $item) ?? abort(404);

        return response()->json(['item' => $this->rows($workspace, [$found])[0] + ['body' => $found->body]]);
    }

    /** PUT agent/help-page/items {items: [{id, show?, topic?, reviewed?}]}: lo que falta leer vuelve en `pending` y lo demás queda. */
    public function choose(Request $request, PublishHelpItems $publish): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $workspace = $this->current->get();
        $data = $request->validate([
            'items' => ['required', 'array', 'list', 'max:'.PublishHelpItems::MAX],
            'items.*.id' => ['required', 'string', 'max:40'],
            'items.*.show' => ['sometimes', 'boolean'],
            'items.*.topic' => ['sometimes', 'nullable', 'string', 'max:40'],
            'items.*.reviewed' => ['sometimes', 'array', 'max:2000'],
            'items.*.reviewed.*' => ['string', 'max:60'],
        ], ['items.max' => __('Elige hasta :max a la vez.', ['max' => number_format(PublishHelpItems::MAX, 0, ',', '.')])]);
        $topics = HelpSettings::topics($workspace);
        $changes = [];
        foreach ($data['items'] as $row) {
            $topic = $row['topic'] ?? null;
            if ($topic !== null && $topic !== HelpTopics::OTHER && ! isset($topics[$topic])) {
                throw ValidationException::withMessages(['items' => __('Ese tema ya no existe. Recarga la página y elige otro.')]);
            }
            $change = ['id' => (string) $row['id'], 'reviewed' => array_values(array_map(strval(...), (array) ($row['reviewed'] ?? [])))];
            if (array_key_exists('show', $row)) {
                $change['show'] = (bool) $row['show'];
            }
            if (array_key_exists('topic', $row)) {
                $change['topic'] = $topic;
            }
            $changes[] = $change;
        }
        $pending = $publish->handle($workspace, $changes, (string) $request->user()?->getAuthIdentifier());
        $items = HelpItems::all($workspace);
        $ids = array_flip(array_column($changes, 'id'));

        return response()->json([
            'pending' => $this->rows($workspace, $pending),
            'items' => $this->rows($workspace, array_values(array_filter($items, fn (HelpItem $item): bool => isset($ids[$item->ref])))),
            'counts' => self::counts($items),
        ]);
    }

    /** Lo que buscaron y no encontraron. */
    public function searches(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => HelpReport::missed($this->current->get())]);
    }

    public function dismiss(string $search): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        abort_unless(HelpReport::done($search), 404);

        return response()->json(['ok' => true]);
    }

    /** POST agent/help-page/searches/{search}/answer {question, answer, help, replaces?}: queda en lo que sabe el agente y, si se elige, en la página. */
    public function answer(Request $request, string $search, SaveKnowledgeSource $save, KnowledgeLimits $limits, RetireKnowledge $retire): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $workspace = $this->current->get();
        $query = HelpReport::query($search) ?? abort(404);
        $data = $request->validate(['question' => ['required', 'string', 'max:500'], 'answer' => ['required', 'string', 'max:5000']] + AgentLessonController::replacesRules());
        $help = SourceHelp::read($request);
        if (! $limits->canAddSources($workspace)) {
            throw ValidationException::withMessages(['answer' => KnowledgeController::sourcesLimitMessage($limits->maxSources($workspace))]);
        }
        SourceHelp::check($workspace, $help, $data['question'], $data['answer']);
        $user = (string) $request->user()?->getAuthIdentifier();
        $source = $save->create($workspace, 'faq', ['question' => $data['question'], 'body' => $data['answer']], null, $user);
        $retire->handle($workspace, array_values(array_map(strval(...), (array) ($data['replaces'] ?? []))), $user, [$source->publicId()]);
        SourceHelp::apply($workspace, $help, $source->refresh(), $user);
        // La misma pregunta en «Lo que le falta saber» queda contestada.
        KnowledgeGap::query()->where('question_hash', RecordKnowledgeGap::hash($query))->where('status', 'open')->update(['status' => 'answered', 'source_id' => $source->id]);
        HelpReport::done($search);

        return response()->json(['source' => KnowledgeController::source($source->refresh()) + SourceHelp::of($workspace, $source)], 201);
    }

    /** POST agent/help-page/preview {title?, intro?, topics?…}: la página con lo que todavía no se ha guardado. */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $workspace = $this->current->get();
        $token = HelpPagePreview::put($workspace, $request->validate(HelpSettings::rules(), HelpSettings::messages()));

        // En la dirección de la plataforma: la de un dominio propio no se deja poner dentro del panel.
        return response()->json(['url' => rtrim((string) config('app.url'), '/').'/p/'.BookingSettings::publicKey($workspace).'/ayuda?vista='.$token]);
    }

    /** @return array<string, mixed> */
    private function state(Workspace $workspace): array
    {
        $site = BookingSettings::site($workspace);
        $version = $site?->getAttribute('plugin_version');

        return [
            'settings' => HelpSettings::for($workspace),
            'default_title' => HelpPagePreview::title($workspace),
            'url' => HelpLinks::page($workspace),
            'counts' => self::counts(HelpItems::all($workspace)),
            'ways' => array_map(fn (array $way): array => ['key' => $way['key'], 'label' => $way['label']], HelpLinks::ways($workspace)),
            // Para ponerla en la web: el bloque llega con el plugin 0.1.32.
            'site' => $site === null ? null : ['url' => $site->url, 'plugin' => $version, 'ready' => ! PluginRelease::older($version, PluginRelease::HELP_PAGE), 'needs' => PluginRelease::HELP_PAGE],
            'can_manage' => Gate::allows('ws.manageInbox'),
        ];
    }

    /**
     * @param  list<HelpItem>  $items
     * @return list<array<string, mixed>>
     */
    private function rows(Workspace $workspace, array $items): array
    {
        [$votes, $base] = [HelpReport::votes(), HelpLinks::open($workspace)];

        return array_map(fn (HelpItem $item): array => [
            'id' => $item->ref, 'kind' => $item->kind, 'title' => $item->title, 'lead' => HelpMarkdown::lead($item->body, self::LEAD), 'topic' => $item->topic, 'state' => $item->state(),
            'findings' => SourceHelp::findings($item->findings), 'url' => $base !== null && $item->visible() ? $base.'/'.$item->slug : null, 'updated_at' => $item->updatedAt?->toIso8601String(),
            'votes' => $votes[$item->ref] ?? ['yes' => 0, 'no' => 0, 'wanted' => []],
        ], $items);
    }

    /**
     * @param  list<HelpItem>  $items
     * @return array{on: int, held: int, off: int}
     */
    private static function counts(array $items): array
    {
        $states = array_count_values(array_map(fn (HelpItem $item): string => $item->state(), $items));

        return ['on' => $states['on'] ?? 0, 'held' => $states['held'] ?? 0, 'off' => $states['off'] ?? 0];
    }
}
