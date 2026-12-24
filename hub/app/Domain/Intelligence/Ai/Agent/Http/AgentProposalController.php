<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\ApplyAgentProposal;
use App\Domain\Intelligence\Ai\Agent\Actions\CheckKnowledgeConflicts;
use App\Domain\Intelligence\Ai\Agent\Actions\ReviewAgentKnowledge;
use App\Domain\Intelligence\Ai\Agent\Jobs\OrganizeKnowledge;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * El agente ordena lo que sabe (0.14.0, inteligencia.md §6.11): las propuestas para revisar, aplicar una opción o
 * descartarla, pedir una revisión ya y, antes de enseñarle algo, saber si choca o repite lo que ya sabe.
 */
final class AgentProposalController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET agent/proposals?status=pending|resolved */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate(['status' => ['nullable', Rule::in(['pending', 'resolved'])]]);
        $status = $data['status'] ?? 'pending';
        ReviewAgentKnowledge::markStale($ws);
        $counts = AgentProposal::query()->where('workspace_id', $ws->id)->selectRaw('status, count(*) as c')->groupBy('status')
            ->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();
        $byKind = AgentProposal::query()->where('workspace_id', $ws->id)->where('status', 'pending')->selectRaw('kind, count(*) as c')->groupBy('kind')
            ->pluck('c', 'kind')->map(fn ($v) => (int) $v)->all();
        $list = AgentProposal::query()->where('workspace_id', $ws->id)
            ->when($status === 'pending', fn ($q) => $q->where('status', 'pending'), fn ($q) => $q->whereIn('status', ['applied', 'dismissed', 'stale']))
            ->orderByDesc($status === 'pending' ? 'id' : 'updated_at')->limit(50)->get();
        if ($status === 'pending') {
            $rank = array_flip(AgentProposal::IMPACTS);
            $list = $list->sortBy(fn (AgentProposal $p) => $rank[$p->impact] ?? 9, SORT_REGULAR)->values();
        }
        $last = Cache::get(ReviewAgentKnowledge::lastRunKey($ws->id));
        $stored = Cache::get(ReviewAgentKnowledge::fingerprintKey($ws->id));

        return response()->json([
            'organize' => AgentSettings::current($ws->id)->learningRules()['organize'],
            'reviewing' => Cache::has(ReviewAgentKnowledge::runningKey($ws->id)),
            'last_review_at' => is_numeric($last) ? now()->setTimestamp((int) $last)->toIso8601String() : null,
            'changed_since_review' => $stored === null || $stored !== KnowledgeInventory::fingerprint($ws),
            'max_pending' => AgentProposal::MAX_PENDING,
            'counts' => [
                'pending' => $counts['pending'] ?? 0, 'applied' => $counts['applied'] ?? 0,
                'dismissed' => $counts['dismissed'] ?? 0, 'stale' => $counts['stale'] ?? 0,
            ],
            'pending_by_kind' => array_combine(AgentProposal::KINDS, array_map(fn (string $k) => $byKind[$k] ?? 0, AgentProposal::KINDS)),
            'data' => $list->map(fn (AgentProposal $p) => self::present($ws, $p))->values()->all(),
        ]);
    }

    /** POST agent/proposals/{proposal}/apply {option} */
    public function apply(Request $request, string $proposal, ApplyAgentProposal $apply): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $p = self::find($ws, $proposal);
        $data = $request->validate(['option' => ['required', 'integer', 'min:0', 'max:9']]);
        $apply->apply($ws, $p, (int) $data['option'], (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => self::present($ws, $p->refresh())]);
    }

    /** POST agent/proposals/{proposal}/dismiss: así está bien (no se vuelve a proponer lo mismo). */
    public function dismiss(Request $request, string $proposal, ApplyAgentProposal $apply): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $p = self::find($ws, $proposal);
        $apply->dismiss($ws, $p, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => self::present($ws, $p->refresh())]);
    }

    /** POST agent/proposals/review: que revise ya todo lo que sabe (como mucho una vez cada 10 minutos). */
    public function review(): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        if (! Cache::add('igr-agent:organize:manual:'.$ws->id, 1, 600)) {
            return response()->json(['queued' => false, 'message' => __('Ya está revisando. Vuelve en unos minutos.')], 429);
        }
        Cache::put(ReviewAgentKnowledge::runningKey($ws->id), 1, 600);
        OrganizeKnowledge::dispatch($ws->id);

        return response()->json(['queued' => true], 202);
    }

    /** POST agent/knowledge/check {text, question?, ref?}: ¿choca o repite algo de lo que ya sabe? */
    public function check(Request $request, CheckKnowledgeConflicts $check): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            'text' => ['required', 'string', 'max:5000'],
            'question' => ['nullable', 'string', 'max:500'],
            'ref' => ['nullable', 'string', 'max:60'],
        ]);

        return response()->json(['conflicts' => $check->handle($ws, (string) $data['text'], $data['question'] ?? null, $data['ref'] ?? null)]);
    }

    /** @return array<string, mixed> */
    public static function present(Workspace $workspace, AgentProposal $p): array
    {
        $items = [];
        foreach ((array) $p->refs as $ref) {
            $items[] = self::itemInfo($workspace, (string) $ref);
        }
        $options = [];
        foreach ((array) $p->options as $o) {
            $options[] = ['label' => (string) ($o['label'] ?? ''), 'note' => isset($o['note']) && $o['note'] !== '' ? (string) $o['note'] : null,
                'changes' => isset($o['page']) ? self::pageRows((array) $o['page']) : self::changeRows($workspace, (array) ($o['changes'] ?? []))];
        }

        return [
            'id' => $p->publicId(), 'kind' => $p->kind, 'impact' => $p->impact, 'title' => $p->title, 'summary' => $p->summary, 'question' => $p->question,
            // Una orden escondida (0.87.0): de dónde salió y qué dice, para abrirla y revisarla.
            'source' => $p->kind === AgentProposal::HIDDEN_ORDER ? ($p->options[0]['source'] ?? null) : null,
            'options' => $options, 'items' => $items, 'status' => $p->status, 'chosen' => $p->chosen, 'origin' => $p->origin,
            'created_at' => $p->created_at?->toIso8601String(), 'resolved_at' => $p->resolved_at?->toIso8601String(),
        ];
    }

    /**
     * Lo que cambió en una página del negocio (0.78.0), con la misma forma que un cambio.
     *
     * @param  array<int, array<string, mixed>>  $changes
     * @return list<array{op: string, ref: string|null, type: string, label: string, question: string|null, before: string|null, after: string|null}>
     */
    private static function pageRows(array $changes): array
    {
        return array_values(array_map(fn (array $c) => [
            'op' => ($c['before'] ?? null) === null ? 'create' : (($c['after'] ?? null) === null ? 'delete' : 'edit'), 'ref' => null, 'type' => 'doc', 'label' => '', 'question' => null,
            'before' => $c['before'] ?? null, 'after' => $c['after'] ?? null,
        ], $changes));
    }

    /**
     * Cada cambio como se muestra: qué parte, el antes (como está ahora) y el después. También para «Entrenar» (0.38.0).
     *
     * @param  array<int, array<string, mixed>>  $changes
     * @return list<array{op: string, ref: string|null, type: string, label: string, question: string|null, before: string|null, after: string|null}>
     */
    public static function changeRows(Workspace $workspace, array $changes): array
    {
        $rows = [];
        foreach ($changes as $c) {
            $ref = isset($c['ref']) ? (string) $c['ref'] : null;
            $before = $ref !== null ? KnowledgeInventory::find($workspace, $ref) : null;
            $rows[] = [
                'op' => (string) ($c['op'] ?? ''),
                'ref' => $ref,
                'type' => $before['type'] ?? self::targetType($c),
                'label' => $before !== null ? $before['label'] : self::targetLabel($c),
                'question' => isset($c['question']) && $c['question'] !== '' ? (string) $c['question'] : ($before['question'] ?? null),
                'before' => $before !== null ? $before['text'] : null,
                'after' => ($c['op'] ?? '') === 'delete' ? null : (string) ($c['text'] ?? ''),
            ];
        }

        return $rows;
    }

    /** @return array{ref: string, type: string, label: string, question: string|null, text: string|null, exists: bool} */
    private static function itemInfo(Workspace $workspace, string $ref): array
    {
        $item = KnowledgeInventory::find($workspace, $ref);

        return $item !== null
            ? ['ref' => $ref, 'type' => $item['type'], 'label' => $item['label'], 'question' => $item['question'], 'text' => mb_strimwidth($item['text'], 0, 600, '…'), 'exists' => true]
            : ['ref' => $ref, 'type' => self::refType($ref), 'label' => '', 'question' => null, 'text' => null, 'exists' => false];
    }

    /** @param array<string, mixed> $c */
    private static function targetType(array $c): string
    {
        return match ((string) ($c['target'] ?? '')) {
            'faq' => 'faq', 'rule' => 'rule', 'profile' => 'profile', default => 'other',
        };
    }

    /** @param array<string, mixed> $c */
    private static function targetLabel(array $c): string
    {
        return match ((string) ($c['target'] ?? '')) {
            'faq' => (string) ($c['question'] ?? ''),
            'profile' => PromptBuilder::PROFILE_LABELS[(string) ($c['key'] ?? 'other')] ?? '',
            default => '',
        };
    }

    private static function refType(string $ref): string
    {
        return match (true) {
            $ref === 'instructions', str_starts_with($ref, 'instructions:') => 'instructions',
            str_starts_with($ref, 'apr_') => 'procedure',
            str_starts_with($ref, 'profile:') => 'profile',
            str_starts_with($ref, 'agl_') => 'rule',
            str_starts_with($ref, 'chk_') => 'doc',
            default => 'faq',
        };
    }

    private static function find(Workspace $workspace, string $publicId): AgentProposal
    {
        $id = PrefixedId::decode(AgentProposal::ID_PREFIX, $publicId);

        return ($id !== null ? AgentProposal::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null) ?? abort(404);
    }
}
