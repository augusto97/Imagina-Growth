<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Queries;

use App\Analytics\Ch;
use App\Domain\Campaigns\Http\CampaignPresenter;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Http\TemplatePresenter;
use App\Domain\Templates\Support\LiquidText;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lo que la lista de campañas muestra de cada una además del dinero (0.61.0, modulos.md M10): a quién va (los segmentos
 * por nombre o «todos»), el mensaje (nombre y el inicio del texto, para la miniatura) y cómo le fue al envío (enviados,
 * entregados, leídos, aperturas reales y clics, con las mismas reglas del reporte: los mensajes vivos más el archivo
 * agregado y las aperturas sin las de Apple MPP desde ClickHouse). Arriba, los enviados del mes y del mismo tramo del mes
 * anterior para comparar. Pocas consultas en total, sin importar cuántas campañas haya.
 */
final class CampaignListDetails
{
    /**
     * @param  Collection<int, Campaign>  $campaigns
     * @return array<string, array{audience: array{all: bool, segments: list<string>, more: int, excluded: int}, message: array{channel: string, name: string, subject: string|null, preview: string|null}|null}>
     */
    public function describe(Workspace $workspace, Collection $campaigns): array
    {
        $segmentIds = [];
        $templateIds = [];
        foreach ($campaigns as $c) {
            foreach ((array) ($c->audience['segments_include'] ?? []) as $id) {
                $raw = PrefixedId::decode(Segment::ID_PREFIX, (string) $id);
                if ($raw !== null) {
                    $segmentIds[$raw] = true;
                }
            }
            $tpl = $this->templateOf($c);
            if ($tpl !== null) {
                $templateIds[$tpl] = true;
            }
        }
        $segments = $segmentIds === [] ? [] : DB::table('segments')->where('workspace_id', $workspace->id)
            ->whereIn('id', array_keys($segmentIds))->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
        $templates = $templateIds === [] ? collect() : DB::table('templates')->where('workspace_id', $workspace->id)
            ->whereIn('id', array_keys($templateIds))->get(['id', 'channel', 'name', 'subject', 'body_text', 'wa_template_id'])->keyBy('id');
        $waIds = $templates->pluck('wa_template_id')->filter()->unique()->values()->all();
        $wa = $waIds === [] ? collect() : DB::table('wa_templates')->where('workspace_id', $workspace->id)->whereIn('id', $waIds)
            ->get(['id', 'name', 'status', 'rejected_reason', 'components'])->keyBy('id');

        $out = [];
        foreach ($campaigns as $c) {
            $include = array_values(array_filter(array_map(
                fn ($id) => $segments[(string) PrefixedId::decode(Segment::ID_PREFIX, (string) $id)] ?? null,
                (array) ($c->audience['segments_include'] ?? []),
            )));
            $message = null;
            $tpl = $templates[$this->templateOf($c) ?? ''] ?? null;
            if ($tpl !== null) {
                $body = trim((string) $tpl->body_text);
                if ($body === '' && $tpl->wa_template_id !== null && isset($wa[$tpl->wa_template_id])) {
                    $body = trim((string) TemplatePresenter::waRow($wa[$tpl->wa_template_id])['body']);
                }
                $message = [
                    'channel' => (string) $tpl->channel,
                    'name' => (string) $tpl->name,
                    'subject' => $tpl->subject !== null ? (string) $tpl->subject : null,
                    // El inicio del texto, sin cortar una variable a la mitad (lo legible lo arma la app).
                    'preview' => $body === '' ? null : self::clip($body, 220),
                ];
            }
            $out[(string) $c->id] = [
                'audience' => [
                    'all' => (bool) ($c->audience['all_contacts'] ?? false),
                    'segments' => array_slice($include, 0, 2),
                    'more' => max(0, count($include) - 2),
                    'excluded' => count((array) ($c->audience['segments_exclude'] ?? [])),
                ],
                'message' => $message,
            ];
        }

        return $out;
    }

    /**
     * Enviados, entregados, leídos, aperturas y clics de cada campaña que ya empezó.
     *
     * @param  list<string>  $ids  IDs internos
     * @param  CarbonImmutable  $since  desde cuándo buscar las aperturas (la primera campaña)
     * @return array<string, array{sent: int, delivered: int, read: int, opened: int, clicked: int}>
     */
    public function delivery(Workspace $workspace, array $ids, CarbonImmutable $since): array
    {
        if ($ids === []) {
            return [];
        }
        $live = DB::table('messages')->where('workspace_id', $workspace->id)->whereIn('campaign_id', $ids)->groupBy('campaign_id')
            ->selectRaw("campaign_id,
                SUM(CASE WHEN sent_at IS NOT NULL OR status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN delivered_at IS NOT NULL OR status IN ('delivered','read') THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN read_at IS NOT NULL THEN 1 ELSE 0 END) AS read_count,
                SUM(CASE WHEN opened_at IS NOT NULL THEN 1 ELSE 0 END) AS opened,
                SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) AS clicked")
            ->get();
        $archived = DB::table('message_archive_daily')->where('workspace_id', $workspace->id)->whereIn('campaign_id', $ids)->where('direction', 'out')
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, SUM(sent) AS sent, SUM(delivered) AS delivered, SUM(read_count) AS read_count, SUM(opened) AS opened, SUM(clicked) AS clicked')
            ->get();
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'opened' => 0, 'clicked' => 0];
        }
        foreach ([$live, $archived] as $rows) {
            foreach ($rows as $row) {
                $id = (string) $row->campaign_id;
                if (! isset($out[$id])) {
                    continue;
                }
                $out[$id]['sent'] += (int) $row->sent;
                $out[$id]['delivered'] += (int) $row->delivered;
                $out[$id]['read'] += (int) $row->read_count;
                $out[$id]['opened'] += (int) $row->opened;
                $out[$id]['clicked'] += (int) $row->clicked;
            }
        }
        // Las aperturas reales, como el reporte: sin ClickHouse se queda la columna.
        $opens = $this->opens($workspace, $ids, $since);
        if ($opens !== null) {
            foreach ($out as $id => $row) {
                $out[$id] = ['opened' => $opens[$id] ?? 0] + $row;
            }
        }

        return $out;
    }

    /**
     * Los mensajes de campaña enviados entre dos momentos (`to` excluido): los vivos y los del archivo agregado.
     *
     * @param  list<string>  $ids  las campañas que estaban saliendo en ese tramo
     */
    public function sentBetween(Workspace $workspace, array $ids, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $live = $ids === [] ? 0 : (int) DB::table('messages')->where('workspace_id', $workspace->id)->whereIn('campaign_id', $ids)
            ->where('sent_at', '>=', $from->utc()->toDateTimeString())->where('sent_at', '<', $to->utc()->toDateTimeString())->count();
        $archived = (int) DB::table('message_archive_daily')->where('workspace_id', $workspace->id)->where('campaign_id', '<>', '')->where('direction', 'out')
            ->where('date', '>=', $from->toDateString())->where('date', '<', $to->toDateString())->sum('sent');

        return $live + $archived;
    }

    private function templateOf(Campaign $c): ?string
    {
        if ($c->template_id !== null) {
            return (string) $c->template_id;
        }
        $first = $c->variants === null ? null : ($c->variantList()[0]['template_id'] ?? null);

        return $first === null ? null : (CampaignPresenter::templateKey((string) $first) ?? (string) $first);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, int>|null
     */
    private function opens(Workspace $workspace, array $ids, CarbonImmutable $since): ?array
    {
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT toString(properties.campaign_id) AS campaign, uniqExact(toString(properties.message_id)) AS n FROM events
                 WHERE workspace_id = {workspace_id:UInt32} AND event = 'message.opened' AND occurred_at >= {since:DateTime64(3)}
                   AND has({ids:Array(String)}, toString(properties.campaign_id))
                   AND toString(properties.is_mpp) != 'true'
                 GROUP BY campaign",
                ['ids' => ExportContactData::chArray($ids), 'since' => $since->utc()->format('Y-m-d H:i:s.v')],
            );
        } catch (Throwable) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['campaign']] = (int) $row['n'];
        }

        return $out;
    }

    /** El inicio del texto hasta `max` letras, sin dejar una variable `{{ … }}` o `{% … %}` cortada. */
    public static function clip(string $text, int $max): string
    {
        return LiquidText::clip($text, $max);
    }
}
