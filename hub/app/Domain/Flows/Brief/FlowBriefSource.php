<?php

declare(strict_types=1);

namespace App\Domain\Flows\Brief;

use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Health\FlowHealthText;
use App\Domain\Flows\Health\FlowSilence;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Says\SaysHealth;
use App\Domain\Flows\Suggestions\MeasureSuggestion;
use App\Domain\Flows\Suggestions\SuggestionView;
use App\Domain\Flows\Support\FlowAttention;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Las automatizaciones en «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.3): la que no está enviando o dejó de correr
 * (`flow_stopped:…`), la mejora de la semana (`flow_suggestion:fsg_…`) y la que quedó peor con un cambio (`flow_worse:fsg_…`).
 *
 * Las que pararon por lo mismo son un solo punto, y su clave es la causa que comparten. Lo que el Inicio ya dice arriba en rojo no se repite: la
 * web sin datos, el WhatsApp desconectado y la plantilla que Meta rechazó solo van en el aviso de la mañana, y la conexión con problemas ni eso,
 * que tiene su propio aviso (`ConnectionAlerts`).
 * Lo que sale a medias («Por revisar») se ve en la lista y no aquí.
 */
final class FlowBriefSource implements BriefSource
{
    private const ABILITY = 'manageMarketing';

    /** Las mejoras que cuidan lo que ya se vende; las demás pueden traer más. */
    private const SAVES = ['coupon_first', 'no_opens', 'idle_last'];

    public function __construct(private readonly SuggestionView $suggestions) {}

    public function group(): string
    {
        return 'flows';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        return $context->role->can(self::ABILITY) ? [...$this->stopped($workspace, $context), ...$this->changes()] : [];
    }

    /** @return list<BriefPoint> */
    private function stopped(Workspace $workspace, BriefContext $context): array
    {
        $flows = Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->orderBy('name')->get()->keyBy('id');
        $versions = FlowHealth::versions($flows);
        $connected = FlowChannels::connected();
        // Sin contar personas: aquí solo importan las que no están enviando.
        $health = array_filter(FlowHealth::of($workspace, $flows, $versions, $connected, []), fn (array $h): bool => $h['state'] === FlowHealth::STOPPED);
        $checks = $health === [] ? collect() : FlowHealthCheck::query()->where('alarm', true)->whereKey(array_keys($health))->get()->keyBy('flow_id');
        $groups = [];
        foreach ($health as $id => $found) {
            $flow = $flows->get($id);
            [$cause, $shared] = $flow === null ? [null, null] : $this->cause($flow, $found, $checks->get($id), $versions->get($id), $connected, $context);
            if ($flow !== null && $cause !== null) {
                $groups[$shared] ??= $cause + ['flows' => []];
                $groups[$shared]['flows'][] = $flow;
            }
        }

        return array_map(fn (string $shared, array $group): BriefPoint => $this->point($shared, $group), array_keys($groups), array_values($groups));
    }

    /**
     * Por qué no envía y qué la une a otras; sin causa, no es un punto: todavía va a su ritmo o ya tiene su propio aviso.
     *
     * @param  array{state: string, cause: string|null, message: string, hint: string|null, action: array{label: string, path: string}|null, since: string|null, failing: list<int>, can_accept: bool}  $found
     * @return array{0: array{why: string, action: array{label: string, path: string}|null, normal: bool, shown: bool}|null, 1: string|null}
     */
    private function cause(Flow $flow, array $found, ?FlowHealthCheck $check, ?FlowVersion $version, FlowChannels $connected, BriefContext $context): array
    {
        $path = (string) ($found['action']['path'] ?? '');
        $live = ['why' => $found['message'], 'action' => $found['action'], 'normal' => false];
        if ($found['cause'] === SaysHealth::CAUSE) {
            // «Si el cliente dice…» sin IA que lea (0.93.0): les pasa a todas, y si el agente está prendido el Inicio ya dice arriba qué tiene la IA.
            return str_starts_with($path, 'flujos/') ? [$live + ['shown' => false], $flow->publicId()] : [$live + ['shown' => self::agentAlert($flow->workspace_id)], 'ai'];
        }
        if (! in_array($found['cause'], [FlowAttention::CHANNEL, FlowAttention::TEMPLATE, FlowAttention::WEBHOOK], true)) {
            return $check === null ? [null, null] : [$this->silence($flow, $check, $context->now), $check->shared_key ?? $flow->publicId()];
        }
        if (str_starts_with($path, 'flujos/')) {
            return [$live + ['shown' => false], $flow->publicId()]; // se arregla en ella misma: el otro sistema no responde o su número ya no está
        }
        if ($found['cause'] === FlowAttention::TEMPLATE) {
            $template = Str::afterLast($path, '/');

            return [$live + ['shown' => self::rejected($flow->workspace_id, $template)], $template];
        }
        $channel = $connected->missing($version?->graph)[0] ?? null;

        return $channel === null ? [null, null] : [$live + ['shown' => $channel === 'whatsapp' && $context->strategies->channelDown('whatsapp')], 'channel:'.$channel];
    }

    /** @return array{why: string, action: array{label: string, path: string}|null, normal: bool, shown: bool} */
    private function silence(Flow $flow, FlowHealthCheck $check, CarbonImmutable $now): array
    {
        // Con la fecha y no «ayer»: el aviso de la mañana se puede leer otro día.
        $words = FlowHealthText::cause($flow, (string) $check->cause, (array) $check->facts, $check->since !== null ? CarbonImmutable::instance($check->since) : null, $now->getTimezone()->getName(), $now, kept: true);

        return ['why' => $words['message'], 'action' => $words['action'], 'normal' => FlowHealth::canAccept($check), 'shown' => $check->cause === FlowSilence::SITE];
    }

    /** @param  array{why: string, action: array{label: string, path: string}|null, normal: bool, shown: bool, flows: list<Flow>}  $group */
    private function point(string $shared, array $group): BriefPoint
    {
        $ids = array_map(fn (Flow $f): string => $f->publicId(), $group['flows']);
        $count = count($ids);
        $action = $group['action'];
        // Si puede ser normal, primero se ve qué pasó: ahí están el botón que lo arregla y «Es normal».
        if ($action === null || $group['normal'] || ($count > 1 && str_starts_with($action['path'], 'flujos/'))) {
            $action = ['label' => (string) __('Ver qué pasó'), 'path' => $count === 1 ? 'flujos/'.$ids[0] : 'flujos?estado='.FlowHealth::STOPPED];
        }

        return new BriefPoint(
            'flow_stopped:'.$shared, $this->group(), BriefPoint::LOSING,
            $count === 1 ? (string) __('«:name» no está enviando', ['name' => $group['flows'][0]->name]) : (string) __(':count automatizaciones no están enviando', ['count' => $count]),
            $group['why'], $action['label'], ['kind' => 'link', 'to' => $action['path'], 'payload' => ['flows' => $ids]],
            ability: self::ABILITY, dismissible: false, noticeOnly: $group['shown'],
        );
    }

    /** @return list<BriefPoint> la mejora de la semana y la que empeoró las cosas */
    private function changes(): array
    {
        ['suggestion' => $card, 'notes' => $notes] = $this->suggestions->overview();
        $out = [];
        foreach ($notes as $note) {
            if ($note['verdict'] === MeasureSuggestion::WORSE && $note['actions'] !== []) {
                $out[] = new BriefPoint('flow_worse:'.$note['id'], $this->group(), BriefPoint::LOSING, (string) __('«:name» funciona peor desde el último cambio', ['name' => $note['flow']['name']]), $note['text'],
                    (string) __('Ver qué pasó'), ['kind' => 'link', 'to' => 'flujos/'.$note['flow']['id'], 'payload' => ['flows' => [$note['flow']['id']]]], ability: self::ABILITY);
            }
        }
        if ($card !== null) {
            $out[] = new BriefPoint('flow_suggestion:'.$card['id'], $this->group(), in_array($card['rule'], self::SAVES, true) ? BriefPoint::IMPROVE : BriefPoint::GAIN,
                (string) __('«:name»: :change', ['name' => $card['flow']['name'], 'change' => Str::lcfirst($card['title'])]), $card['why'], (string) __('Ver el cambio'),
                ['kind' => 'flow_change', 'to' => 'flujos/'.$card['flow']['id'].'?mejora='.$card['id'], 'payload' => ['suggestion' => $card['id'], 'flows' => [$card['flow']['id']]]], ability: self::ABILITY);
        }

        return $out;
    }

    /** ¿Dice el Inicio arriba que el agente no puede responder? (`HomeConversations::alerts`: con el agente prendido) */
    private static function agentAlert(string $workspaceId): bool
    {
        $agent = AgentSettings::current($workspaceId);

        return $agent->enabled && $agent->default_mode !== 'off';
    }

    /** ¿Ya lo dice arriba el Inicio («Meta rechazó 1 plantilla», `HomeConversations::alerts`)? */
    private static function rejected(string $workspaceId, string $template): bool
    {
        return DB::table('templates')->join('wa_templates', 'wa_templates.id', '=', 'templates.wa_template_id')->where('templates.workspace_id', $workspaceId)->where('templates.id', TemplateRef::decode($template))
            ->where('templates.status', '!=', 'archived')->whereIn('wa_templates.status', ['REJECTED', 'PAUSED', 'DISABLED'])->exists();
    }
}
