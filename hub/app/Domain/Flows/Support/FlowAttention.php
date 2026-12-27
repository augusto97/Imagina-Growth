<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Por qué una automatización activa no está enviando algo (0.84.0, modulos.md M09): lo que `Health\FlowHealth` (0.89.0) dice con el motivo
 * en palabras y el sitio donde se arregla. Antes seguía «Activa» y nadie se enteraba.
 *
 * - `channel`: la conexión por la que sale tiene un problema (`ChannelHealth`) o Meta la restringió.
 * - `template`: Meta pausó, rechazó, desactivó o está revisando su plantilla de WhatsApp (`WhatsAppApproval`).
 * - `webhook`: el otro sistema al que avisa no responde (`WebhookDown`).
 *
 * Que le falte el canal del todo lo dice `FlowChannels::missing`. Con todo bien son dos consultas para toda la lista: solo se
 * pregunta por la plantilla que no está aprobada en uno de los números conectados.
 */
final class FlowAttention
{
    public const CHANNEL = 'channel';

    public const TEMPLATE = 'template';

    public const WEBHOOK = 'webhook';

    /**
     * Lo primero que hay que revisar en cada una; las que están bien no salen. `blocked`: cuántos de sus mensajes no salen por eso
     * (0.89.0): si son todos, no está enviando; si son algunos, sale a medias.
     *
     * @param  array<string, array<string, mixed>|null>  $graphs  por automatización activa, la versión que está enviando
     * @return array<string, array{kind: string, waiting: bool, message: string, path: string, blocked: int}>
     */
    public static function of(Workspace $workspace, array $graphs): array
    {
        $attention = self::channels($workspace, $graphs);
        foreach (self::templates($workspace->id, $graphs) as $flowId => $problems) {
            // Primero lo que alguien tiene que arreglar; en revisión solo falta esperar a Meta.
            usort($problems, fn (array $a, array $b): int => ($a['code'] === WhatsAppApproval::PENDING) <=> ($b['code'] === WhatsAppApproval::PENDING));
            $first = $problems[0];
            $waiting = $first['code'] === WhatsAppApproval::PENDING;
            $attention[$flowId] ??= [
                'kind' => self::TEMPLATE,
                'waiting' => $waiting,
                'message' => $waiting ? __('Meta está revisando la plantilla «:name». Los mensajes esperan y salen solos cuando la apruebe.', ['name' => $first['name'] ?? '']) : $first['message'],
                'path' => 'plantillas/'.TemplateRef::encode($first['template_id']),
                'blocked' => count($problems),
            ];
        }
        $calling = array_map(strval(...), array_keys(array_filter($graphs, fn (?array $graph): bool => self::nodes($graph, NodeTypes::WEBHOOK) !== [])));
        foreach (WebhookDown::of($workspace->id, $calling) as $flowId => $down) {
            $attention[$flowId] ??= ['kind' => self::WEBHOOK, 'waiting' => false, 'message' => $down['message'], 'path' => WebhookDown::path(PrefixedId::encode(Flow::ID_PREFIX, $flowId), $down['node']), 'blocked' => 0];
        }

        return $attention;
    }

    /**
     * Las plantillas de WhatsApp que cada una no puede enviar ahora. `wa_template_id`: la de Meta que lo impide.
     *
     * @param  array<string, array<string, mixed>|null>  $graphs
     * @return array<string, non-empty-list<array{code: string, message: string, name: string|null, template_id: string, wa_template_id: string|null}>>
     */
    public static function templates(string $workspaceId, array $graphs): array
    {
        $steps = [];
        foreach ($graphs as $flowId => $graph) {
            foreach (self::nodes($graph, NodeTypes::SEND_WHATSAPP) as $config) {
                $steps[(string) $flowId][] = [
                    'id' => is_string($config['template_id'] ?? null) && $config['template_id'] !== '' ? TemplateRef::decode($config['template_id']) : null,
                    'key' => is_string($config['template_key'] ?? null) && $config['template_key'] !== '' ? $config['template_key'] : null,
                    'number' => self::number($config),
                ];
            }
        }
        if ($steps === []) {
            return [];
        }
        $all = array_merge(...array_values($steps));
        $rows = DB::table('templates')->leftJoin('wa_templates', fn ($j) => $j->on('wa_templates.id', '=', 'templates.wa_template_id')->on('wa_templates.workspace_id', '=', 'templates.workspace_id'))
            ->where('templates.workspace_id', $workspaceId)->where('templates.channel', Channel::WhatsApp->value)->where('templates.status', '!=', 'archived')
            ->where(fn ($q) => $q->whereIn('templates.id', array_values(array_unique(array_filter(array_column($all, 'id')))))
                ->orWhereIn('templates.library_key', array_values(array_unique(array_filter(array_column($all, 'key'))))))
            ->orderByDesc('templates.updated_at')
            ->get(['templates.id', 'templates.library_key', 'templates.status', 'templates.wa_template_id', 'wa_templates.status as wa_status', 'wa_templates.channel_account_id']);
        $sender = new WhatsAppSender($workspaceId);
        $connected = array_map(fn (ChannelAccount $a): string => $a->id, $sender->numbers());
        $known = [];
        $out = [];
        foreach ($steps as $flowId => $list) {
            foreach ($list as $step) {
                $row = self::pick($rows, $step['id'], $step['key']);
                if ($row === null || ($step['number'] === null && $row->wa_status === 'APPROVED' && in_array((string) $row->channel_account_id, $connected, true))) {
                    continue;
                }
                $id = (string) $row->id;
                $key = $id.'|'.($step['number'] ?? '');
                if (! array_key_exists($key, $known)) {
                    $known[$key] = WhatsAppApproval::issue($workspaceId, $id, $step['number']);
                }
                if ($known[$key] !== null) {
                    $number = $step['number'] !== null ? array_values(array_filter($sender->numbers(), fn (ChannelAccount $a): bool => $a->id === $step['number']))[0] ?? null : null;
                    $wa = $number !== null ? $sender->version($number, $id)?->id : $row->wa_template_id;
                    $out[$flowId][] = $known[$key] + ['template_id' => $id, 'wa_template_id' => $wa !== null ? (string) $wa : null];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>|null>  $graphs
     * @return array<string, array{kind: string, waiting: bool, message: string, path: string, blocked: int}>
     */
    private static function channels(Workspace $workspace, array $graphs): array
    {
        $accounts = ChannelAccount::query()->sends()->whereIn('status', ChannelAccount::CONNECTED)->orderByDesc('is_default')->orderBy('created_at')->get();
        $why = [];
        foreach ($accounts as $account) {
            $why[$account->id] = ChannelHealth::notice($account, (string) ($workspace->timezone ?: 'America/Bogota'))['message'] ?? null;
        }
        if (array_filter($why) === []) {
            return [];
        }
        $out = [];
        foreach ($graphs as $flowId => $graph) {
            foreach ([NodeTypes::SEND_WHATSAPP => 'whatsapp', NodeTypes::SEND_EMAIL => 'email', NodeTypes::SEND_SMS => 'sms'] as $type => $channel) {
                foreach (self::nodes($graph, $type) as $config) {
                    $number = $channel === 'whatsapp' ? self::number($config) : null;
                    $account = $number !== null ? $accounts->firstWhere('id', $number) : $accounts->first(fn (ChannelAccount $a): bool => $a->channel->value === $channel);
                    if ($account !== null && ($why[$account->id] ?? null) !== null) {
                        $out[(string) $flowId] ??= ['kind' => self::CHANNEL, 'waiting' => false, 'message' => $why[$account->id], 'path' => 'conexiones', 'blocked' => 0];
                        $out[(string) $flowId]['blocked']++;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * La que usaría el paso (`TemplateRef::resolve`): por ID o, por clave, la última lista para enviar; si no hay, la última.
     *
     * @param  Collection<int, \stdClass>  $rows
     */
    private static function pick(Collection $rows, ?string $id, ?string $key): ?\stdClass
    {
        $row = $id !== null ? $rows->firstWhere('id', $id) : null;
        if ($row !== null || $key === null) {
            return $row;
        }
        $mine = $rows->where('library_key', $key);

        return $mine->first(fn (\stdClass $r): bool => $r->status === 'ready' || $r->wa_status === 'APPROVED') ?? $mine->first();
    }

    /**
     * @param  array<string, mixed>|null  $graph
     * @return list<array<string, mixed>>
     */
    private static function nodes(?array $graph, string $type): array
    {
        $out = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            if (is_array($node) && ($node['type'] ?? null) === $type) {
                $out[] = (array) ($node['config'] ?? []);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $config */
    private static function number(array $config): ?string
    {
        $id = $config['channel_account_id'] ?? null;

        return is_string($id) && $id !== '' ? PrefixedId::decode(ChannelAccount::ID_PREFIX, $id) ?? $id : null;
    }
}
