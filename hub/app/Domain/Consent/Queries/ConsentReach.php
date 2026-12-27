<?php

declare(strict_types=1);

namespace App\Domain\Consent\Queries;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11; cumplimiento.md §2 y §3): por canal, cuántas
 * personas dieron permiso de marketing (en número y en % de los contactos), cuántas tienen el dato y nunca se les pidió
 * (no aceptaron, no dijeron que no ni están por confirmar), cómo cambia (altas y bajas de los últimos 30 días y por
 * semana), de dónde llegan los permisos y qué hacer para subirlos.
 *
 * Cuenta los contactos que se pueden promocionar: sin fusionar ni borrar y sin una relación que apague el marketing
 * (familia, equipo, proveedores y los tipos propios así marcados, `ContactRelationship::keysWithout('marketing')`).
 * Solo cifras: ningún dato de una persona.
 */
final class ConsentReach
{
    /** Los canales de mensajes con permiso de marketing que se muestran. */
    public const CHANNELS = ['whatsapp', 'email', 'sms'];

    /** Días de «cómo cambia» y semanas de la serie. */
    public const CHANGE_DAYS = 30;

    public const WEEKS = 8;

    /** Cuántos orígenes se muestran por canal (el resto va en «otros»). */
    public const TOP_SOURCES = 4;

    /** Los widgets del sitio que piden datos (para la sugerencia de activar uno). */
    public const CAPTURE_KINDS = ['popup', 'embedded_form', 'bar', 'spin_wheel', 'teaser', 'two_step', 'quiz'];

    /**
     * @return array{
     *     total: int,
     *     channels: list<array{channel: string, connected: bool, granted: int, pct: float, reachable: int, missing: int, pending: int,
     *         granted_30d: int, revoked_30d: int, weeks: list<array{from: string, granted: int, revoked: int}>,
     *         sources: list<array{source: string, n: int}>}>,
     *     tips: list<array{key: string, channel: string|null, n: int|null}>
     * }
     */
    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $ws = $workspace->id;
        $total = $this->people($ws)->count();
        $since = $now->subDays(self::CHANGE_DAYS);
        $weeksFrom = $now->subDays(7 * self::WEEKS);

        $connected = DB::table('channel_accounts')->where('workspace_id', $ws)->where('provider', '!=', ChannelAccount::MAILBOX)->whereIn('status', ChannelAccount::CONNECTED)
            ->distinct()->pluck('channel')->map(fn ($c) => (string) $c)->all();

        // Los permisos vigentes de las personas que cuentan, por canal y estado (una consulta).
        $status = DB::table('contact_consents as cc')->where('cc.workspace_id', $ws)->where('cc.purpose', 'marketing')
            ->whereIn('cc.channel', self::CHANNELS)->whereIn('cc.contact_id', $this->peopleIds($ws))
            ->groupBy('cc.channel', 'cc.status')->selectRaw('cc.channel, cc.status, COUNT(*) AS n')->get();

        // De dónde llegan: la familia del origen (`form:cf7:12` → `form`).
        $sources = DB::table('contact_consents as cc')->where('cc.workspace_id', $ws)->where('cc.purpose', 'marketing')
            ->where('cc.status', 'granted')->whereIn('cc.channel', self::CHANNELS)->whereIn('cc.contact_id', $this->peopleIds($ws))
            ->groupByRaw("cc.channel, SUBSTRING_INDEX(COALESCE(cc.source, ''), ':', 1)")
            ->selectRaw("cc.channel, SUBSTRING_INDEX(COALESCE(cc.source, ''), ':', 1) AS family, COUNT(*) AS n")->get();

        // Cómo cambia: personas distintas que dieron o quitaron el permiso en los últimos 30 días.
        $change = DB::table('consent_events')->where('workspace_id', $ws)->where('purpose', 'marketing')
            ->whereIn('channel', self::CHANNELS)->where('occurred_at', '>=', $since)->where('occurred_at', '<=', $now)
            ->groupBy('channel', 'action')->selectRaw('channel, action, COUNT(DISTINCT contact_id) AS n')->get();

        $events = DB::table('consent_events')->where('workspace_id', $ws)->where('purpose', 'marketing')
            ->whereIn('channel', self::CHANNELS)->where('occurred_at', '>=', $weeksFrom)->where('occurred_at', '<=', $now)
            ->select(['channel', 'action', 'occurred_at'])->orderBy('occurred_at')->get();

        $channels = [];
        foreach (self::CHANNELS as $channel) {
            $granted = (int) ($status->first(fn ($r) => $r->channel === $channel && $r->status === 'granted')->n ?? 0);
            $pending = (int) ($status->first(fn ($r) => $r->channel === $channel && $r->status === 'pending_double_optin')->n ?? 0);
            $bidx = $channel === 'email' ? 'email_bidx' : 'phone_bidx';
            $reachable = $this->people($ws)->whereNotNull($bidx)->count();
            $missing = $this->people($ws)->whereNotNull($bidx)
                ->whereNotExists(fn (Builder $q) => $q->from('contact_consents')->whereColumn('contact_consents.contact_id', 'contacts.id')
                    ->where('contact_consents.workspace_id', $ws)->where('contact_consents.channel', $channel)
                    ->where('contact_consents.purpose', 'marketing')->whereIn('contact_consents.status', ['granted', 'revoked', 'pending_double_optin']))
                ->count();

            $weeks = [];
            for ($i = self::WEEKS - 1; $i >= 0; $i--) {
                $from = $now->subDays(7 * ($i + 1));
                $to = $now->subDays(7 * $i);
                $inWeek = $events->filter(function ($e) use ($channel, $from, $to): bool {
                    $at = CarbonImmutable::parse((string) $e->occurred_at);

                    return $e->channel === $channel && $at->greaterThanOrEqualTo($from) && ($at->lessThan($to) || $to->equalTo($at));
                });
                $weeks[] = [
                    'from' => $from->toDateString(),
                    'granted' => $inWeek->where('action', 'granted')->count(),
                    'revoked' => $inWeek->where('action', 'revoked')->count(),
                ];
            }

            $bySource = $sources->where('channel', $channel)->map(fn ($r) => ['source' => $this->family((string) $r->family), 'n' => (int) $r->n])
                ->groupBy('source')->map(fn ($g, $k) => ['source' => (string) $k, 'n' => (int) $g->sum('n')])
                ->sortBy([['n', 'desc'], ['source', 'asc']])->values();
            $top = $bySource->take(self::TOP_SOURCES)->all();
            $rest = (int) $bySource->slice(self::TOP_SOURCES)->sum('n');
            if ($rest > 0) {
                $top[] = ['source' => 'other', 'n' => $rest];
            }

            $channels[] = [
                'channel' => $channel,
                'connected' => in_array($channel, $connected, true),
                'granted' => $granted,
                'pct' => $total > 0 ? round($granted * 100 / $total, 1) : 0.0,
                'reachable' => $reachable,
                'missing' => $missing,
                'pending' => $pending,
                'granted_30d' => (int) ($change->first(fn ($r) => $r->channel === $channel && $r->action === 'granted')->n ?? 0),
                'revoked_30d' => (int) ($change->first(fn ($r) => $r->channel === $channel && $r->action === 'revoked')->n ?? 0),
                'weeks' => $weeks,
                'sources' => array_values($top),
            ];
        }

        return ['total' => $total, 'channels' => $channels, 'tips' => $this->tips($workspace, $channels, $since)];
    }

    /**
     * Qué hacer para subirlo, de lo que más mueve a lo que menos, solo lo que aplica (hasta tres).
     *
     * @param  list<array{channel: string, connected: bool, granted: int, missing: int, sources: list<array{source: string, n: int}>}>  $channels
     * @return list<array{key: string, channel: string|null, n: int|null}>
     */
    private function tips(Workspace $workspace, array $channels, CarbonImmutable $since): array
    {
        $ws = $workspace->id;
        $byChannel = collect($channels)->keyBy('channel');
        $wa = $byChannel->get('whatsapp');
        $tips = [];

        // Quien ya te escribió por WhatsApp y no te ha dado permiso: pedírselo en el chat (K12).
        if ($wa !== null && $wa['connected'] && $wa['missing'] > 0) {
            $tips[] = ['key' => 'ask_in_chat', 'channel' => 'whatsapp', 'n' => $wa['missing']];
        }

        $hasSite = DB::table('sites')->where('workspace_id', $ws)->where('status', '!=', 'disconnected')->exists();
        $capture = DB::table('onsite_widgets')->where('workspace_id', $ws)->where('status', 'active')
            ->whereIn('kind', self::CAPTURE_KINDS)->exists();
        if ($hasSite && ! $capture) {
            $tips[] = ['key' => 'capture_widget', 'channel' => null, 'n' => null];
        }

        $links = DB::table('whatsapp_links')->where('workspace_id', $ws)->where('status', 'active')->exists();
        if ($wa !== null && $wa['connected'] && ! $links) {
            $tips[] = ['key' => 'whatsapp_link', 'channel' => 'whatsapp', 'n' => null];
        }

        $imported = DB::table('contact_consents')->where('workspace_id', $ws)->where('source', 'import')->exists();
        if (! $imported) {
            $tips[] = ['key' => 'import', 'channel' => null, 'n' => null];
        }

        // Un permiso de correo sin canal de correo no se usa: conectarlo.
        $email = $byChannel->get('email');
        if ($email !== null && ! $email['connected'] && $email['granted'] > 0) {
            $tips[] = ['key' => 'connect_email', 'channel' => 'email', 'n' => $email['granted']];
        }

        return array_slice($tips, 0, 3);
    }

    /** Las familias de origen que la pantalla nombra; las demás van como `other`. */
    private function family(string $family): string
    {
        return match (true) {
            in_array($family, ['checkout', 'form', 'widget', 'landing', 'web_chat', 'import', 'admin', 'manual', 'api', 'preference_center'], true) => $family,
            in_array($family, ['whatsapp', 'whatsapp_reply', 'whatsapp_button', 'whatsapp_history', 'whatsapp_resume', 'wa_link', 'team_request'], true) => 'whatsapp',
            str_contains($family, 'lead') => 'lead_ads',
            default => 'other',
        };
    }

    /** Las personas que cuentan: sin fusionar ni borrar y que se pueden promocionar. */
    private function people(string $ws): Builder
    {
        return DB::table('contacts')->where('contacts.workspace_id', $ws)->whereNull('contacts.merged_into_id')
            ->whereNull('contacts.deleted_at')
            ->where(fn (Builder $q) => $q->whereNull('contacts.relationship')
                ->orWhereNotIn('contacts.relationship', ContactRelationship::keysWithout('marketing')));
    }

    private function peopleIds(string $ws): Builder
    {
        return $this->people($ws)->select('contacts.id');
    }
}
