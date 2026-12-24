<?php

declare(strict_types=1);

namespace Tests\Feature\Agency;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Un cambio en cada tipo de pieza de {@see RolloutPieces} (0.94.0): `one` es el lugar que mejora la agencia y `other`, uno distinto que toca el
 * cliente. Así un mismo recorrido prueba los seis tipos.
 */
final class RolloutEdits
{
    public const KINDS = ['flow', 'segment', 'widget', 'template', 'campaign', 'agent'];

    /** Lo que hay en el lugar que mejora la agencia. */
    public static function one(string $kind, Workspace $ws, string $id): mixed
    {
        return RolloutPieces::in($ws, fn () => match ($kind) {
            'flow' => self::step(self::flow($id), 'tips')?->subject,
            'segment' => Segment::findByPublicId($id)?->definition['conditions'][0]['value'],
            'widget' => OnsiteWidget::findByPublicId($id)?->content['title'],
            'template' => Template::findByPublicId($id)?->subject,
            'campaign' => Template::query()->find(Campaign::findByPublicId($id)?->template_id)?->subject,
            default => collect(AgentConfig::draftSnapshot($ws->id)['settings']['instruction_sections'])->firstWhere('key', 'envios')['body'] ?? null,
        });
    }

    /** Lo que hay en el otro lugar. */
    public static function other(string $kind, Workspace $ws, string $id): mixed
    {
        return RolloutPieces::in($ws, fn () => match ($kind) {
            'flow' => collect(self::graph(self::flow($id))['nodes'])->firstWhere('id', 'pause')['config']['duration']['value'],
            'segment' => Segment::findByPublicId($id)?->definition['conditions'][1]['value'],
            'widget' => OnsiteWidget::findByPublicId($id)?->content['body'],
            'template' => Template::findByPublicId($id)?->body_html,
            'campaign' => Campaign::findByPublicId($id)?->send_mode,
            default => AgentConfig::draftSnapshot($ws->id)['settings']['personality']['emojis'],
        });
    }

    /** Cambia el lugar que mejora la agencia. */
    public static function setOne(string $kind, Workspace $ws, string $id, User $user, string $to): void
    {
        RolloutPieces::in($ws, function () use ($kind, $ws, $id, $user, $to): void {
            match ($kind) {
                'flow' => self::step(self::flow($id), 'tips')?->update(['subject' => $to]),
                'segment' => ($s = Segment::findByPublicId($id))?->update(['definition' => array_replace_recursive($s->definition, ['conditions' => [0 => ['value' => mb_strlen($to)]]])]),
                'widget' => ($w = OnsiteWidget::findByPublicId($id))?->update(['content' => ['title' => $to] + $w->content]),
                'template' => Template::findByPublicId($id)?->update(['subject' => $to]),
                'campaign' => Template::query()->find(Campaign::findByPublicId($id)?->template_id)?->update(['subject' => $to]),
                default => self::agent($ws, $user, fn (AgentSettings $s) => $s->instruction_sections = [$s->instruction_sections[0], ['body' => $to] + $s->instruction_sections[1]]),
            };
        });
    }

    /** Cambia el otro lugar. */
    public static function setOther(string $kind, Workspace $ws, string $id, User $user): mixed
    {
        RolloutPieces::in($ws, function () use ($kind, $ws, $id, $user): void {
            if ($kind === 'flow') {
                $flow = self::flow($id);
                $graph = self::graph($flow);
                foreach ($graph['nodes'] as $i => $node) {
                    if ($node['id'] === 'pause') {
                        $graph['nodes'][$i]['config']['duration']['value'] = 5;
                    }
                }
                app(SaveFlow::class)->handle($flow, ['graph' => $graph], $user->id);

                return;
            }
            match ($kind) {
                'segment' => ($s = Segment::findByPublicId($id))?->update(['definition' => array_replace_recursive($s->definition, ['conditions' => [1 => ['value' => 'MX']]])]),
                'widget' => ($w = OnsiteWidget::findByPublicId($id))?->update(['content' => ['body' => 'Solo cosas buenas'] + $w->content]),
                'template' => Template::findByPublicId($id)?->update(['body_html' => '<p>Escrito a mano por su equipo.</p>']),
                'campaign' => Campaign::findByPublicId($id)?->update(['send_mode' => 'best_time']),
                default => self::agent($ws, $user, fn (AgentSettings $s) => $s->personality = ['emojis' => 'some'] + (array) $s->personality),
            };
        });

        return self::other($kind, $ws, $id);
    }

    /** La borran en el cliente. */
    public static function drop(string $kind, Workspace $ws, string $id): void
    {
        RolloutPieces::in($ws, function () use ($kind, $id): void {
            match ($kind) {
                'flow' => Flow::findByPublicId($id)?->update(['status' => Flow::ARCHIVED]),
                'segment' => Segment::findByPublicId($id)?->delete(),
                'widget' => OnsiteWidget::findByPublicId($id)?->delete(),
                'template' => Template::findByPublicId($id)?->update(['status' => 'archived']),
                default => Campaign::findByPublicId($id)?->delete(),
            };
        });
    }

    private static function flow(string $id): Flow
    {
        return Flow::findByPublicId($id) ?? throw new \RuntimeException("No está la automatización {$id}");
    }

    /** @return array<string, mixed> el recorrido que se ve: el borrador si hay */
    public static function graph(Flow $flow): array
    {
        return (array) ($flow->draftVersion() ?? $flow->currentVersion())?->graph;
    }

    /** El mensaje de un paso. */
    public static function step(Flow $flow, string $step): ?Template
    {
        $node = collect(self::graph($flow)['nodes'])->firstWhere('id', $step);

        return Template::findByPublicId((string) ($node['config']['template_id'] ?? ''));
    }

    private static function agent(Workspace $ws, User $user, callable $change): void
    {
        $settings = AgentSettings::query()->where('workspace_id', $ws->id)->firstOrFail();
        $change($settings);
        $settings->save();
        app(AgentConfig::class)->publish($ws, $user->id);
    }
}
