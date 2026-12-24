<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Support\HiddenOrders;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/**
 * «La página «X» trae un texto que intenta darle órdenes a tu agente» (0.87.0, docs/diseno/agente-pregunta-equipo.md §7): una tarjeta en
 * «Por revisar» con la fuente y lo que dice, y un aviso a quien administra el agente. **Una vez por fuente**: con la tarjeta esperando o ya
 * revisada no se avisa otra vez por el mismo texto; sí, si aparece uno distinto o si la fuente se limpió y volvió a traerlo.
 */
final class ReportHiddenOrder
{
    private const EXCERPT = 180;

    /** @param  array{type: string, ref: string, name: string, url: string|null, text: string}  $found */
    public function handle(Workspace $workspace, array $found): ?AgentProposal
    {
        $type = in_array($found['type'], HiddenOrders::TYPES, true) ? $found['type'] : 'store';
        $name = trim($found['name']);
        $url = $found['url'];
        if ($type === 'page' || $type === 'file') {
            $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $found['ref']);
            $source = $id !== null ? KnowledgeSource::query()->where('workspace_id', $workspace->id)->find($id) : null;
            if ($source === null) {
                return null;
            }
            $url = $source->url;
            $name = $name !== '' ? $name : (string) ($source->file_name ?? $source->url);
        }
        $fingerprint = HiddenOrders::fingerprint($type, $found['ref']);
        $text = mb_strimwidth(trim($found['text']), 0, self::EXCERPT, '…');
        $about = ['type' => $type, 'ref' => $found['ref'], 'name' => mb_substr($name, 0, 120), 'url' => $url, 'text' => $text];
        $proposal = AgentProposal::query()->where('workspace_id', $workspace->id)->where('fingerprint', $fingerprint)->first();
        if ($proposal !== null) {
            $before = $proposal->options[0]['source']['text'] ?? null;
            if ($proposal->status === 'pending' || ($before === $text && $proposal->status !== 'stale')) {
                if ($proposal->status === 'pending' && $before !== $text) {
                    $proposal->forceFill(['options' => self::options($about)])->save();
                }

                return $proposal;
            }
        }
        $title = self::title($type, $about['name']);
        $proposal ??= new AgentProposal(['workspace_id' => $workspace->id, 'fingerprint' => $fingerprint]);
        $proposal->forceFill([
            'kind' => AgentProposal::HIDDEN_ORDER, 'impact' => 'high', 'title' => $title, 'summary' => self::summary($type), 'question' => null, 'options' => self::options($about),
            'refs' => [], 'versions' => [], 'status' => 'pending', 'chosen' => null, 'origin' => 'rules', 'resolved_by' => null, 'resolved_at' => null, 'created_at' => now(),
        ])->save();

        $admins = ReviewAgentKnowledge::reviewers($workspace->id);
        if ($admins !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'agent.knowledge', group: 'conversations', title: $title, body: __('Tu agente no le hace caso. Mira qué dice y de dónde salió.'),
                path: 'bandeja/agente?seccion=revisar&parte=orden', dedupe: 'agent-hidden-order:'.$workspace->id.':'.$fingerprint.':'.sha1($text), userIds: $admins,
            ));
        }

        return $proposal;
    }

    /**
     * @param  array{type: string, ref: string, name: string, url: string|null, text: string}  $about
     * @return list<array{label: string, changes: list<array<string, string>>, source: array<string, string|null>}>
     */
    private static function options(array $about): array
    {
        return [['label' => __('Listo, ya lo revisé'), 'changes' => [], 'source' => $about]];
    }

    private static function title(string $type, string $name): string
    {
        $say = fn (string $named, string $plain): string => $name !== '' ? __($named, ['name' => mb_strimwidth($name, 0, 80, '…')]) : __($plain);

        return match ($type) {
            'page' => $say('La página «:name» trae un texto que intenta darle órdenes a tu agente', 'Una página trae un texto que intenta darle órdenes a tu agente'),
            'file' => $say('El archivo «:name» trae un texto que intenta darle órdenes a tu agente', 'Un archivo trae un texto que intenta darle órdenes a tu agente'),
            'product' => $say('El producto «:name» trae un texto que intenta darle órdenes a tu agente', 'Un producto trae un texto que intenta darle órdenes a tu agente'),
            'question' => $say('Una pregunta del producto «:name» trae un texto que intenta darle órdenes a tu agente', 'Una pregunta de un producto trae un texto que intenta darle órdenes a tu agente'),
            'review' => $say('Una reseña de «:name» trae un texto que intenta darle órdenes a tu agente', 'Una reseña trae un texto que intenta darle órdenes a tu agente'),
            'system' => $say('«:name» devolvió un texto que intenta darle órdenes a tu agente', 'Un sistema conectado devolvió un texto que intenta darle órdenes a tu agente'),
            default => __('Un dato de tu tienda trae un texto que intenta darle órdenes a tu agente'),
        };
    }

    private static function summary(string $type): string
    {
        $what = match ($type) {
            'page' => __('Tu agente no lo lee ni le hace caso; lo demás de la página lo sigue usando. Si no reconoces ese texto, ábrela y quítalo.'),
            'file' => __('Tu agente no lo lee ni le hace caso; lo demás del archivo lo sigue usando. Si no reconoces ese texto, quítalo y sube el archivo de nuevo.'),
            'system' => __('Tu agente no lo lee ni le hace caso; los demás datos los sigue usando. Muéstraselo a quien maneja ese sistema.'),
            'review', 'question' => __('Tu agente no lo lee ni le hace caso. Si es de alguien que quiere engañarlo, puedes ocultarla.'),
            default => __('Tu agente no lo lee ni le hace caso; lo demás lo sigue usando. Si no reconoces ese texto, quítalo en tu tienda.'),
        };

        return $what.' '.__('Si lo escribió tu equipo para el agente, ponlo en sus instrucciones: ahí sí lo sigue.');
    }
}
