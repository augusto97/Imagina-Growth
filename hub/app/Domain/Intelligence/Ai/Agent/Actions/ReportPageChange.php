<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Una página del negocio cambió un precio o una política y el agente la volvió a leer solo (0.78.0, inteligencia.md §6.8).
 * El agente ya usa lo nuevo (la página manda); aquí queda en «Por revisar» el antes y el después, con lo demás que sabe
 * que todavía dice la cifra de antes. Sin IA. Una tarjeta por página: si vuelve a cambiar, se actualiza la misma.
 */
final class ReportPageChange
{
    private const MAX_ITEMS = 5;

    /** @param non-empty-list<array{before: string|null, after: string|null}> $changes */
    public function handle(Workspace $workspace, KnowledgeSource $source, array $changes): AgentProposal
    {
        $refs = self::stillSaysOld($workspace, $changes);
        $title = __('Cambió tu página «:title»', ['title' => mb_strimwidth($source->title, 0, 90, '…')]);
        $fingerprint = sha1('page|'.$source->id);
        $proposal = AgentProposal::query()->where('workspace_id', $workspace->id)->where('fingerprint', $fingerprint)->first()
            ?? new AgentProposal(['workspace_id' => $workspace->id, 'fingerprint' => $fingerprint]);
        $proposal->forceFill([
            'kind' => 'page', 'impact' => $refs !== [] ? 'high' : 'medium', 'title' => $title,
            'summary' => $refs !== [] ? __('El agente ya usa lo nuevo, pero en otras partes de lo que sabe todavía está la cifra de antes. Cámbiala para que no responda dos cosas.')
                : __('El agente ya usa lo nuevo. Mira que esté bien.'),
            'question' => null, 'options' => [['label' => __('Entendido'), 'changes' => [], 'page' => $changes]],
            'refs' => $refs, 'versions' => [], 'status' => 'pending', 'chosen' => null, 'origin' => 'rules',
            'resolved_by' => null, 'resolved_at' => null, 'created_at' => now(),
        ])->save();

        $admins = ReviewAgentKnowledge::reviewers($workspace->id);
        if ($admins !== []) {
            // Una vez al día aunque cambien varias páginas.
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'agent.knowledge', group: 'conversations', title: $title,
                body: __('Cambió un precio o una política. El agente ya usa lo nuevo; revisa que esté bien.'),
                path: 'bandeja/agente?seccion=revisar&parte=orden', dedupe: 'agent-page:'.$workspace->id.':'.now()->format('Ymd'), userIds: $admins,
            ));
        }

        return $proposal;
    }

    /**
     * Lo demás que sabe (ficha, preguntas, textos, reglas) con una cifra que la página ya no dice.
     *
     * @param  list<array{before: string|null, after: string|null}>  $changes
     * @return list<string>
     */
    private static function stillSaysOld(Workspace $workspace, array $changes): array
    {
        $figures = fn (string $key): array => explode(' ', ReviewAgentKnowledge::digits(implode(' · ', array_filter(array_column($changes, $key)))));
        // Con tres cifras o más («12.000», «150»): un «30» suelto aparece en todas partes.
        $old = array_filter(array_diff($figures('before'), $figures('after')), fn (string $n) => strlen($n) >= 3);
        if ($old === []) {
            return [];
        }
        $refs = [];
        foreach (KnowledgeInventory::items($workspace, false) as $item) {
            if (array_intersect($old, explode(' ', ReviewAgentKnowledge::digits($item['text']))) !== []) {
                $refs[] = $item['ref'];
            }
        }

        return array_slice($refs, 0, self::MAX_ITEMS);
    }
}
