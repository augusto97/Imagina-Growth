<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Analytics\Ch;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Enrichment\ChannelClassifier;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Los anuncios que trajeron a cada persona (0.94.0): los chats que abrió desde uno (`ad_chat_arrivals`), los formularios de anuncios que
 * llenó (`lead_ad_leads`), las visitas a la web que vinieron de uno (ClickHouse) y lo que traía el enlace de un formulario o una página de
 * la app (`leads.source`). En lote: una consulta por fuente, sean diez personas o veinte mil.
 *
 * Si dos perfiles se unieron, cuenta lo de los dos: MariaDB pasa sus filas al que quedó; en ClickHouse la visita puede decir el de antes.
 */
final class AdTouches
{
    private const PLATFORMS = [ChannelClassifier::PAID_META => 'meta', ChannelClassifier::PAID_GOOGLE => 'google',
        ChannelClassifier::PAID_TIKTOK => 'tiktok', ChannelClassifier::PAID_LINKEDIN => 'linkedin'];

    private const CLICK_IDS = ['gclid', 'gbraid', 'wbraid', 'fbclid', 'ttclid', 'li_fat_id'];

    /** Personas por consulta cuando se piden por su nombre (compras de hace meses). */
    private const CHUNK = 500;

    /** Segundos que puede tardar en nacer el lead de una cita después de ella. */
    private const LEAD_MARGIN = 600;

    /** Una visita pasa a `sessions` cuando termina: las de estas horas se leen también de los eventos. */
    private const OPEN_HOURS = 3;

    public function __construct(private readonly ChannelClassifier $channels) {}

    /**
     * @param  array<string, array{0: int, 1: int}>  $people  persona → el primer y el último momento en que pidió una cita (Unix)
     * @param  int  $window  segundos hacia atrás que cuentan
     * @param  int  $since  desde cuándo son las citas del periodo: quien pidió algo antes (la compra de su paquete) se busca aparte
     * @return array{people: array<string, list<AdTouch>>, own: array<string, AdTouch>} por persona, sin orden; y por cita (ULID), el clic que
     *                                                                                  traía el enlace con el que se agendó: su lead nació un instante después de ella
     */
    public function load(Workspace $workspace, array $people, int $window, int $since): array
    {
        $out = ['people' => [], 'own' => []];
        if ($people === []) {
            return $out;
        }
        $merged = $this->merged($workspace);
        $recent = array_filter($people, fn (array $m): bool => $m[0] >= $since);
        if ($recent !== []) {
            $this->collect($workspace, min(array_column($recent, 0)) - $window, max(array_column($recent, 1)), null, $merged, $people, $out);
        }
        foreach (array_chunk(array_diff_key($people, $recent), self::CHUNK, true) as $some) {
            $this->collect($workspace, min(array_column($some, 0)) - $window, max(array_column($some, 1)), array_map('strval', array_keys($some)), $merged, $some, $out);
        }

        return $out;
    }

    /**
     * Lo que dice el origen de un lead o de un apartado: la red y la campaña, si el enlace venía de un anuncio.
     *
     * @param  array<string, mixed>  $source
     */
    public function fromLink(array $source, int $at): ?AdTouch
    {
        $text = fn (string $k): ?string => is_scalar($source[$k] ?? null) && trim((string) $source[$k]) !== '' ? trim((string) $source[$k]) : null;
        $platform = self::PLATFORMS[(string) $text('channel')] ?? null;
        if ($platform === null) {
            $platform = self::PLATFORMS[$this->channels->classify([
                'utm' => ['source' => $text('utm_source'), 'medium' => $text('utm_medium'), 'campaign' => $text('utm_campaign')],
                'click_ids' => array_filter(array_combine(self::CLICK_IDS, array_map($text, self::CLICK_IDS)), fn (?string $v): bool => $v !== null),
            ])] ?? null;
        }

        return $platform === null ? null : new AdTouch($at, $platform, $text('campaign_id') ?? $text('utm_campaign'), $text('ad_id'), AdTouch::WEB);
    }

    /**
     * @param  list<string>|null  $ids  null: cualquiera
     * @param  array<string, string>  $merged
     * @param  array<string, array{0: int, 1: int}>  $people  las que interesan
     * @param  array{people: array<string, list<AdTouch>>, own: array<string, AdTouch>}  $out
     */
    private function collect(Workspace $workspace, int $from, int $to, ?array $ids, array $merged, array $people, array &$out): void
    {
        $rows = fn (Builder $table, string $at, int $end): Builder => $table->where('workspace_id', $workspace->id)->where($at, '>=', gmdate('Y-m-d H:i:s', $from))
            ->where($at, '<=', gmdate('Y-m-d H:i:s', $end))->when($ids !== null, fn (Builder $q) => $q->whereIn('contact_id', $ids))->select('contact_id');

        foreach ($rows(DB::table('ad_chat_arrivals'), 'arrived_at', $to)->addSelect('ad_id')->selectRaw('UNIX_TIMESTAMP(arrived_at) AS at')->cursor() as $r) {
            $contact = (string) $r->contact_id;
            if (isset($people[$contact])) {
                $out['people'][$contact][] = new AdTouch((int) $r->at, 'meta', null, self::text($r->ad_id), AdTouch::CHAT);
            }
        }
        // Un formulario de Meta sin campaña ni anuncio lo llenó alguien que lo vio sin que pagaran por mostrárselo.
        foreach ($rows(DB::table('lead_ad_leads'), 'received_at', $to)->whereNotNull('contact_id')->where('is_test', false)->whereIn('platform', self::PLATFORMS)
            ->where(fn (Builder $q) => $q->where('platform', '<>', 'meta')->orWhereNotNull('ad_id')->orWhereNotNull('campaign_id'))
            ->addSelect(['platform', 'campaign_id', 'ad_id'])->selectRaw('UNIX_TIMESTAMP(received_at) AS at')->cursor() as $r) {
            $contact = (string) $r->contact_id;
            if (isset($people[$contact])) {
                $out['people'][$contact][] = new AdTouch((int) $r->at, $r->platform, self::text($r->campaign_id), self::text($r->ad_id), AdTouch::FORM);
            }
        }
        // Las páginas y los formularios de la app: el enlace del anuncio traía el clic o las etiquetas. El de un anuncio con formulario ya se contó.
        // El lead de una cita nace un instante después de ella, y si apartó la hora y pagó después, con el apartado: por eso el margen.
        foreach ($rows(DB::table('leads'), 'created_at', $to + self::LEAD_MARGIN)->whereNotIn('origin', ['meta_lead_ads', 'google_lead_form', 'linkedin_lead_form'])
            ->whereRaw("source REGEXP '\"(utm_medium|gclid|gbraid|wbraid|ttclid|li_fat_id)\"|paid_(meta|google|tiktok|linkedin)'")
            ->addSelect(['source', 'origin', 'origin_ref'])->selectRaw('UNIX_TIMESTAMP(created_at) AS at')->cursor() as $r) {
            $contact = (string) $r->contact_id;
            $source = isset($people[$contact]) ? json_decode((string) $r->source, true) : null;
            $touch = is_array($source) ? $this->fromLink($source, (int) $r->at) : null;
            if ($touch !== null) {
                $out['people'][$contact][] = $touch;
                if ($r->origin === 'booking' && $r->origin_ref !== null) {
                    $out['own'][substr((string) $r->origin_ref, -26)] = $touch;
                }
            }
        }
        foreach ($this->visits($workspace, $from, $to, $ids === null ? null : self::withMerged($ids, $merged)) as $r) {
            $contact = $merged[(string) $r['contact']] ?? (string) $r['contact'];
            foreach (isset($people[$contact]) ? (array) $r['visits'] : [] as [$at, $landing, $campaign]) {
                $out['people'][$contact][] = new AdTouch((int) $at, self::PLATFORMS[$landing], self::text($campaign), null, AdTouch::WEB);
            }
        }
    }

    /**
     * Las visitas pagadas de las que se sabe la persona: las terminadas y las que todavía no (`OPEN_HOURS`). Sin `FINAL`: una visita guardada
     * dos veces trae a la persona a la misma hora y desde el mismo anuncio, y no cambia cuál fue el último.
     *
     * @param  list<string>|null  $ids
     * @return list<array<string, mixed>> una fila por persona, con la hora, el canal y la etiqueta de cada visita
     */
    private function visits(Workspace $workspace, int $from, int $to, ?array $ids): array
    {
        $paid = "'".implode("','", array_keys(self::PLATFORMS))."'";
        $params = ['from' => gmdate('Y-m-d H:i:s', $from), 'to' => gmdate('Y-m-d H:i:s', $to)];
        $sources = ["SELECT anonymous_id, contact_id, started_at, toString(channel) AS landing, utm_campaign AS campaign
            FROM sessions
            WHERE workspace_id = {workspace_id:UInt32} AND started_at >= {from:DateTime64(3)} AND started_at <= {to:DateTime64(3)} + INTERVAL 1 SECOND AND channel IN ({$paid})"];
        $open = now()->getTimestamp() - self::OPEN_HOURS * 3600;
        if ($to >= $open) {
            $params['open'] = gmdate('Y-m-d H:i:s', max($open, $from));
            $sources[] = "SELECT argMinIf(anonymous_id, occurred_at, anonymous_id != '') AS anonymous_id, argMaxIf(contact_id, occurred_at, contact_id != '') AS contact_id,
                min(occurred_at) AS started_at, argMinIf(toString(channel), occurred_at, channel != '') AS landing, argMinIf(utm_campaign, occurred_at, utm_campaign != '') AS campaign
            FROM events
            WHERE workspace_id = {workspace_id:UInt32} AND source_type = 'browser' AND session_id != '' AND occurred_at >= {open:DateTime64(3)} AND occurred_at <= {to:DateTime64(3)} + INTERVAL 1 SECOND
            GROUP BY session_id HAVING landing IN ({$paid})";
        }
        $only = $ids === null ? "contact != ''" : 'contact IN ('.implode(',', array_map(fn (string $id): string => "'".preg_replace('/[^0-9A-Za-z]/', '', $id)."'", $ids)).')';

        // Quien es dueño hoy de esa navegación (`identity_map`) manda sobre lo que se sabía al llegar el evento.
        return Ch::forWorkspace($workspace)->select("SELECT if(im.owner != '', im.owner, v.contact_id) AS contact, groupArray((toUnixTimestamp(v.started_at), v.landing, v.campaign)) AS visits
            FROM (".implode(' UNION ALL ', $sources).") AS v
            LEFT JOIN (SELECT anonymous_id, argMax(contact_id, linked_at) AS owner FROM identity_map WHERE workspace_id = {workspace_id:UInt32} GROUP BY anonymous_id) AS im
                ON im.anonymous_id = v.anonymous_id
            WHERE {$only} GROUP BY contact", $params);
    }

    /**
     * Los perfiles que se unieron a otro → el que quedó.
     *
     * @return array<string, string>
     */
    private function merged(Workspace $workspace): array
    {
        $into = [];
        foreach (DB::table('contacts')->where('workspace_id', $workspace->id)->whereNotNull('merged_into_id')->get(['id', 'merged_into_id']) as $r) {
            $into[(string) $r->id] = (string) $r->merged_into_id;
        }
        foreach ($into as $id => $winner) {
            for ($i = 0; $i < 10 && isset($into[$winner]); $i++) {
                $winner = $into[$winner];
            }
            $into[$id] = $winner;
        }

        return $into;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, string>  $merged
     * @return list<string>
     */
    private static function withMerged(array $ids, array $merged): array
    {
        return array_values(array_unique([...$ids, ...array_keys(array_intersect($merged, $ids))]));
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
