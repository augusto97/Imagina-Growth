<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Audience;

use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A quién llega de verdad una audiencia (asistente de campañas, paso «A quién»): cuántos contactos tiene y, por canal,
 * cuántos aceptaron recibir marketing por él (consentimiento vigente) y si el canal está conectado. Para WhatsApp, el
 * costo aproximado de escribirle a todos ellos con la tarifa de marketing de Meta de su país (WaRateCard), en dólares
 * y en la moneda del negocio. La cifra exacta (horario, frecuencia, supresiones) la da la revisión (ReviewCampaign).
 */
final class AudienceReach
{
    public const CHANNELS = ['whatsapp', 'email', 'sms'];

    public function __construct(private readonly AudienceQuery $audience, private readonly ExchangeRates $fx) {}

    /**
     * `whatsapp_cost.fx` (revisión 2026-12): la tasa y la fuente que hay que citar junto al monto en la moneda del negocio.
     *
     * @param  array<string, mixed>  $definition
     * @return array{total: int, channels: array<string, array{consented: int, connected: bool}>, whatsapp_cost: array{usd: float, local: float|null, currency: string, fx: array{currency: string, fx: array{rate: float|null, date: string|null, source: string|null, manual: bool, stale: bool}, attribution_url: string|null}|null}|null}
     */
    public function handle(Workspace $workspace, array $definition, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $total = $this->audience->count($workspace, $definition);
        $connected = DB::table('channel_accounts')->where('workspace_id', $workspace->id)->where('provider', '!=', ChannelAccount::MAILBOX)->whereIn('status', ChannelAccount::CONNECTED)->pluck('channel')->unique()->all();
        $channels = [];
        $cost = null;
        foreach (self::CHANNELS as $channel) {
            $consented = $total === 0 ? 0 : $this->consented($workspace, $definition, $channel)->count();
            $channels[$channel] = ['consented' => $consented, 'connected' => in_array($channel, $connected, true)];
        }
        if ($channels['whatsapp']['consented'] > 0) {
            $rows = $this->consented($workspace, $definition, 'whatsapp')
                ->selectRaw("UPPER(COALESCE(NULLIF(c.country, ''), ?)) AS country, COUNT(*) AS n", [$workspace->country ?: 'CO'])
                ->groupBy('country')->get();
            $usd = 0.0;
            foreach ($rows as $row) {
                $usd += (int) $row->n * (WaRateCard::rate((string) $row->country, 'marketing', $now) ?? 0.0);
            }
            $currency = (string) ($workspace->currency ?: 'USD');
            $rate = $this->fx->perUsd($currency, $now);
            $cost = [
                'usd' => round($usd, 4),
                'local' => $rate !== null ? round($usd * $rate, 2) : null,
                'currency' => $currency,
                'fx' => $rate !== null ? $this->fx->conversionMeta(['USD'], $currency) : null,
            ];
        }

        return ['total' => $total, 'channels' => $channels, 'whatsapp_cost' => $cost];
    }

    /** Cuántas personas aceptaron promociones por ese canal (0.84.0): a quienes les llega una fecha del calendario. Diez minutos en caché. */
    public function accepted(Workspace $workspace, string $channel): int
    {
        return (int) Cache::remember(RedisKey::for($workspace->id, 'campaigns:accepted:'.$channel), 600,
            fn (): int => $this->consented($workspace, AudienceQuery::normalize(['all_contacts' => true]), $channel)->count());
    }

    /** @param array<string, mixed> $definition */
    private function consented(Workspace $workspace, array $definition, string $channel): Builder
    {
        return $this->audience->query($workspace, $definition)
            ->whereExists(fn ($s) => $s->from('contact_consents as cr')->whereColumn('cr.contact_id', 'c.id')
                ->where('cr.workspace_id', $workspace->id)->where('cr.channel', $channel)
                ->where('cr.purpose', 'marketing')->where('cr.status', 'granted'));
    }
}
