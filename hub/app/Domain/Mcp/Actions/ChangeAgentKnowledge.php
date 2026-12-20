<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Actions;

use App\Domain\Intelligence\Ai\Agent\Actions\ApplyKnowledgeChanges;
use App\Domain\Intelligence\Ai\Agent\Actions\TrainAgent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeChanges;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lo que Claude (u otro cliente MCP) cambia en lo que sabe el agente con IA (0.70.0, docs/api-publica.md §11): la ficha,
 * las secciones de las instrucciones, las preguntas frecuentes y las reglas, con la misma forma y los mismos topes de
 * «Entrenar» (KnowledgeChanges) y aplicados por ApplyKnowledgeChanges.
 *
 * - **Todo o nada:** si un cambio no es válido (no existe, no se puede cambiar, pasa el tope, deja lo mismo, se repite
 *   o cambió desde que Claude lo leyó), no se aplica ninguno y se dice cuál y por qué, para que Claude lo corrija.
 * - **Quién lo aplica:** se aplica directo solo si la conexión es de una persona que administra la bandeja
 *   (`ws.manageInbox`, conexión con OAuth) y no pidió revisión. Si no (quien solo atiende la bandeja, o un token sin
 *   persona), va a «Por revisar» como una propuesta `taught` con `origin` = `mcp` y avisa a quienes administran la
 *   bandeja, igual que «Entrenar».
 * - Hasta `AgentProposal::MAX_PENDING` propuestas de Claude esperando; una igual a una que ya espera no se repite.
 */
final class ChangeAgentKnowledge
{
    public const MAX_CHANGES = 20;

    public const ORIGIN = 'mcp';

    public function __construct(
        private readonly ApplyKnowledgeChanges $apply,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $raw  los cambios como llegan (op, ref, target, key, question, text, version)
     * @param  string|null  $userId  la persona de la conexión (OAuth) o null (token sin persona)
     * @param  bool  $canApply  la persona administra la bandeja
     * @param  bool  $review  la persona pidió mandarlo a revisión aunque pueda aplicarlo
     * @return array{status: 'applied'|'review', changes: list<array<string, string>>, created: list<string>, proposal: string|null, already: bool}
     *
     * @throws ValidationException `changes` con lo que no se pudo (nada se aplica)
     */
    public function handle(Workspace $workspace, array $raw, ?string $userId, bool $canApply, bool $review, string $clientName, ?string $clientId): array
    {
        $changes = $this->validated($workspace, $raw);
        $refs = KnowledgeChanges::refs($changes);
        if ($canApply && ! $review && $userId !== null) {
            $created = $this->apply->handle($workspace, $changes, $userId, 'manual', [], 'changes');
            $this->audit->handle('agent.knowledge_changed_by_mcp', null, ['client' => $clientId, 'changes' => count($changes), 'refs' => $refs, 'created' => $created],
                $workspace->id, null, $userId);

            return ['status' => 'applied', 'changes' => $changes, 'created' => $created, 'proposal' => null, 'already' => false];
        }

        return $this->propose($workspace, $changes, $refs, $userId, $clientName, $clientId);
    }

    /**
     * @param  list<array<string, mixed>>  $raw
     * @return list<array<string, string>>
     */
    private function validated(Workspace $workspace, array $raw): array
    {
        if ($raw === []) {
            throw ValidationException::withMessages(['changes' => __('No llegó ningún cambio.')]);
        }
        if (count($raw) > self::MAX_CHANGES) {
            throw ValidationException::withMessages(['changes' => __('Son muchos cambios a la vez: manda hasta :max.', ['max' => self::MAX_CHANGES])]);
        }
        $byRef = [];
        foreach (KnowledgeInventory::items($workspace, false) as $item) {
            $byRef[$item['ref']] = $item;
        }
        $changes = [];
        $problems = [];
        $seen = [];
        foreach (array_values($raw) as $i => $c) {
            $ref = trim((string) ($c['ref'] ?? ''));
            $op = (string) ($c['op'] ?? '');
            $item = $ref !== '' ? ($byRef[$ref] ?? null) : null;
            $version = trim((string) ($c['version'] ?? ''));
            $label = (string) ($item['label'] ?? $ref);
            $problem = match (true) {
                ! in_array($op, ['edit', 'delete', 'create'], true) => (string) __('«op» debe ser edit, delete o create.'),
                $op !== 'create' && $ref === '' => (string) __('Falta «ref»: la parte que se cambia (sale de get_agent_knowledge).'),
                $op !== 'create' && $item === null => (string) __('No existe «:ref»: vuelve a leer con get_agent_knowledge.', ['ref' => $ref]),
                $op !== 'create' && ($item['editable'] ?? false) !== true => (string) __('«:label» no se cambia desde aquí (los procedimientos y los textos largos se editan en el panel).', ['label' => $label]),
                $op !== 'create' && isset($seen[$ref]) => (string) __('«:ref» está dos veces: junta los cambios en uno.', ['ref' => $ref]),
                $op !== 'create' && $version !== '' && $version !== ($item['version'] ?? '') => (string) __('«:label» cambió desde que lo leíste: vuelve a leer con get_agent_knowledge.', ['label' => $label]),
                default => null,
            };
            $valid = $problem === null ? KnowledgeChanges::valid($c, null, $byRef) : null;
            if ($problem === null && $valid === null) {
                $problem = $op === 'delete' ? (string) __('No se puede borrar.') : (string) __('No es un cambio válido: falta el texto (o la pregunta), pasa el tope de largo, la parte de la ficha no existe o deja lo mismo que ya está.');
            }
            if ($problem !== null || $valid === null) {
                $problems[] = (string) __('Cambio :n: :problem', ['n' => $i + 1, 'problem' => $problem ?? '']);

                continue;
            }
            if ($op !== 'create') {
                $seen[$ref] = true;
            }
            $changes[] = $valid;
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['changes' => $problems]);
        }

        /** @var list<array<string, string>> $changes */
        return $changes;
    }

    /**
     * @param  list<array<string, string>>  $changes
     * @param  list<string>  $refs
     * @return array{status: 'review', changes: list<array<string, string>>, created: list<string>, proposal: string, already: bool}
     */
    private function propose(Workspace $workspace, array $changes, array $refs, ?string $userId, string $clientName, ?string $clientId): array
    {
        $versions = array_filter(KnowledgeInventory::versions($workspace, $refs), fn ($v) => $v !== null);
        $fingerprint = AgentProposal::fingerprintOf('taught', $versions + ['@mcp' => sha1((string) json_encode($changes))]);
        $existing = AgentProposal::query()->where('workspace_id', $workspace->id)->where('fingerprint', $fingerprint)->first();
        if ($existing !== null && $existing->status === 'pending') {
            return ['status' => 'review', 'changes' => $changes, 'created' => [], 'proposal' => $existing->publicId(), 'already' => true];
        }
        if ($existing !== null) {
            $fingerprint = AgentProposal::fingerprintOf('taught', $versions + ['@mcp' => (string) Str::ulid()]);
        }
        $waiting = AgentProposal::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->where('origin', self::ORIGIN)->count();
        if ($waiting >= AgentProposal::MAX_PENDING) {
            throw ValidationException::withMessages(['changes' => __('Ya hay :n cambios de Claude esperando revisión. Pide que los revisen en «Por revisar» antes de mandar más.', ['n' => $waiting])]);
        }
        $name = $userId !== null ? trim((string) DB::table('users')->where('id', $userId)->value('name')) : '';
        $summary = $name !== ''
            ? __(':name lo propuso desde Claude (conexión «:client»).', ['name' => $name, 'client' => $clientName])
            : __('Lo propuso la conexión «:client» por MCP.', ['client' => $clientName]);
        $proposal = AgentProposal::query()->create([
            'workspace_id' => $workspace->id, 'kind' => 'taught', 'impact' => 'medium', 'title' => TrainAgent::title($workspace, $changes),
            'summary' => $summary, 'question' => null, 'options' => [['label' => __('Aplicar'), 'changes' => $changes]],
            'refs' => $refs, 'versions' => $versions, 'status' => 'pending', 'origin' => self::ORIGIN, 'fingerprint' => $fingerprint,
        ]);
        $admins = array_values(DB::table('workspace_user')->where('workspace_id', $workspace->id)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('manageInbox') === true && (string) $r->user_id !== $userId)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all());
        if ($admins !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'agent.knowledge', group: 'conversations',
                title: $name !== '' ? __(':name propuso un cambio para tu agente con IA desde Claude', ['name' => $name]) : __('Claude propuso un cambio para tu agente con IA'),
                body: $proposal->title, path: 'bandeja/agente?seccion=revisar&parte=orden',
                dedupe: 'agent-mcp:'.$proposal->id, userIds: $admins,
            ));
        }
        $this->audit->handle('agent.proposal_by_mcp', $proposal, ['client' => $clientId, 'proposal' => $proposal->publicId(), 'changes' => count($changes), 'refs' => $refs],
            $workspace->id, null, $userId);

        return ['status' => 'review', 'changes' => $changes, 'created' => [], 'proposal' => $proposal->publicId(), 'already' => false];
    }
}
