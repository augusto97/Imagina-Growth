<?php

declare(strict_types=1);

namespace App\Domain\ImaginaProposals\Http;

use App\Domain\ImaginaProposals\Models\ProposalConnection;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Conectar Imagina Proposals (0.80.0, api-publica.md §8.4): la dirección para pegar allá, el secreto que devuelve y a qué
 * etapa pasa el lead con cada aviso. Permiso `manageApi`. El secreto nunca vuelve a salir.
 */
final class ProposalConnectionController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET integrations/imagina-proposals */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.manageApi');

        return $this->present(ProposalConnection::query()->first());
    }

    /** POST integrations/imagina-proposals: crea la dirección (o devuelve la que ya hay). */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $userId = $request->user()?->getAuthIdentifier();

        return $this->present(ProposalConnection::query()->firstOrCreate(['workspace_id' => $this->current->id()], ['created_by' => is_string($userId) ? $userId : null]));
    }

    /** PUT integrations/imagina-proposals {secret?, stages?} */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $connection = ProposalConnection::query()->first() ?? abort(404);
        $rules = ['secret' => ['sometimes', 'nullable', 'string', 'min:16', 'max:120'], 'stages' => ['sometimes', 'array']];
        foreach (ProposalConnection::STEPS as $step) {
            $rules['stages.'.$step] = ['nullable', 'string', Rule::in(array_column($this->stages(), 'key'))];
        }
        $data = $request->validate($rules);
        $first = ! $connection->isReady();
        if (is_string($data['secret'] ?? null) && trim($data['secret']) !== '') {
            $connection->secret = trim($data['secret']);
        }
        if (array_key_exists('stages', $data)) {
            $connection->stages = array_filter(array_intersect_key($data['stages'], array_flip(ProposalConnection::STEPS)), 'is_string');
        }
        $connection->save();
        $this->audit->handle($first && $connection->isReady() ? 'imagina_proposals.connected' : 'imagina_proposals.updated', $connection, ['stages' => $connection->stages ?? []], $connection->workspace_id);

        return $this->present($connection);
    }

    /** DELETE integrations/imagina-proposals: deja de recibir. Lo que ya quedó en los leads se conserva. */
    public function destroy(): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $connection = ProposalConnection::query()->first() ?? abort(404);
        $this->audit->handle('imagina_proposals.disconnected', $connection, [], $connection->workspace_id);
        $connection->delete();

        return $this->present(null);
    }

    private function present(?ProposalConnection $c): JsonResponse
    {
        return new JsonResponse([
            'connection' => $c === null ? null : [
                'url' => $c->url(), 'ready' => $c->isReady(), 'stages' => (object) ($c->stages ?? []),
                'last_event_at' => $c->last_event_at?->toIso8601String(), 'last_result' => $c->last_result,
            ],
            'stages' => $this->stages(),
        ]);
    }

    /**
     * Las etapas del embudo principal, sin las perdidas.
     *
     * @return list<array{key: string, label: string}>
     */
    private function stages(): array
    {
        return array_values(array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label']],
            array_filter(Pipelines::default($this->current->id())->stages, fn (array $s) => $s['kind'] !== 'lost')));
    }
}
