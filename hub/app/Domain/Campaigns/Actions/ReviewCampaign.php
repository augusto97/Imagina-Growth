<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Calls\Support\CallingRequirements;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Messaging\Support\SmsRates;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

/**
 * Paso 5 del asistente (modulos.md M10): cuántos recibirán la campaña, cuánto
 * costará y quiénes quedan fuera y por qué, antes de aprobarla.
 *
 * La revisión de cumplimiento usa SendPolicy::check (sin reservar cupos) a la
 * hora planeada de cada contacto. Con audiencias grandes revisa una muestra
 * aleatoria de SAMPLE contactos y extrapola (`estimated: true`).
 */
final class ReviewCampaign
{
    public const SAMPLE = 3000;

    /** Costo de un correo con Amazon SES, en USD **[verificar]** (USD 0,10 por cada 1.000). */
    public const EMAIL_RATE_USD = 0.0001;

    public function __construct(
        private readonly AudienceQuery $audience,
        private readonly SendPolicy $policy,
        private readonly ExchangeRates $fx,
    ) {}

    /**
     * @return array{cost: array<string, mixed>, compliance: array<string, mixed>}
     */
    public function handle(Workspace $workspace, Campaign $campaign, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $total = $this->audience->count($workspace, $campaign->audience ?? []);
        $holdout = (int) round($total * $campaign->holdout_pct / 100);
        $reachable = $total - $holdout;

        $compliance = $this->compliance($workspace, $campaign, $total, $now);
        $cost = $this->cost($workspace, $campaign, $compliance['allowed_ratio'], $reachable, $now);
        unset($compliance['allowed_ratio']);
        $compliance['holdout'] = $holdout;
        $compliance['audience'] = $total;
        $compliance['template_issues'] = self::templateIssues($campaign);
        $compliance['coupon_issues'] = self::couponIssues($campaign);
        $compliance['message_issues'] = self::messageIssues($workspace, $campaign);
        // Dominio de correo nuevo (0.75.0): cuántos días tomará con el tope de cada día.
        $account = self::account($campaign);
        $compliance['warmup'] = $account === null ? null : SendCaps::warmupPlan($account,
            max(0, $compliance['will_send'] + (int) array_sum(array_column($compliance['deferred'], 'count')) - $holdout),
            CarbonImmutable::instance($campaign->send_at ?? $now), (string) ($workspace->country ?: 'CO'), $workspace->timezone);
        $compliance['meta_limit'] = self::metaLimit($campaign, $account,
            max(0, $compliance['will_send'] + (int) array_sum(array_column($compliance['deferred'], 'count')) - $holdout));

        $campaign->forceFill(['cost_estimate' => $cost, 'compliance_check' => $compliance])->save();

        return ['cost' => $cost, 'compliance' => $compliance];
    }

    /**
     * El límite diario de Meta (0.78.0): cuántas personas nuevas al día puede recibir de tu número y en cuántos días saldría
     * repartida (`daily_cap`). Se propone el 90 %: el resto queda para los avisos automáticos, que gastan el mismo límite.
     * null si cabe en un día, si Meta no pone límite o si no se conoce.
     *
     * @return array{limit: int, recipients: int, per_day: int, days: int, spread: bool}|null
     */
    private static function metaLimit(Campaign $campaign, ?ChannelAccount $account, int $recipients): ?array
    {
        $limit = $account?->provider === 'meta_cloud' ? CallingRequirements::limitOf($account->messaging_limit_tier) : null;
        if ($limit === null || $limit <= 0 || ($recipients <= $limit && $campaign->daily_cap === null)) {
            return null;
        }
        $perDay = $campaign->daily_cap ?? max(1, (int) floor($limit * 0.9));

        return ['limit' => $limit, 'recipients' => $recipients, 'per_day' => $perDay, 'days' => max(1, (int) ceil($recipients / $perDay)), 'spread' => $campaign->daily_cap !== null];
    }

    /**
     * Lo que le falta al mensaje de cada variante para poder enviarse (0.78.0): un correo sin asunto o vacío, un SMS sin cómo
     * darse de baja, un dato sin llenar en WhatsApp. `schedule` no aprueba la campaña con ninguno.
     *
     * @return list<array{variant: string, code: string, message: string}>
     */
    public static function messageIssues(Workspace $workspace, Campaign $campaign): array
    {
        $issues = [];
        foreach ($campaign->variantList() as $variant) {
            $template = $variant['template_id'] !== null ? Template::query()->find($variant['template_id']) : null;
            foreach ($template !== null ? TemplateChecks::blockers($template, $workspace) : [] as $check) {
                $issues[] = ['variant' => $variant['key'], 'code' => $check['code'], 'message' => $check['message']];
            }
        }

        return $issues;
    }

    /** La cuenta que envía: el número elegido en la campaña o la de siempre del canal. */
    private static function account(Campaign $campaign): ?ChannelAccount
    {
        return $campaign->channel_account_id !== null
            ? ChannelAccount::query()->find($campaign->channel_account_id)
            : ChannelAccount::defaultFor(Channel::from($campaign->channel));
    }

    /** @return array<string, mixed> */
    private function compliance(Workspace $workspace, Campaign $campaign, int $total, CarbonImmutable $now): array
    {
        $channel = Channel::from($campaign->channel);
        $account = self::account($campaign);
        // En automático, cada persona se revisa con el número que de verdad le va a escribir (0.77.0): su calidad manda.
        $template = $channel === Channel::WhatsApp && $campaign->channel_account_id === null ? $campaign->variantList()[0]['template_id'] : null;
        $sender = $template !== null ? new WhatsAppSender($workspace->id) : null;
        $query = $this->audience->query($workspace, $campaign->audience ?? [])->select('c.id');
        $estimated = $total > self::SAMPLE;
        $ids = $estimated
            ? $query->inRandomOrder()->limit(self::SAMPLE)->pluck('c.id')->all()
            : $query->pluck('c.id')->all();

        $allowed = 0;
        $deferred = [];
        $denied = [];
        $firstSend = null;
        $lastSend = null;
        foreach (array_chunk(array_values(array_map(strval(...), $ids)), 500) as $chunk) {
            $sender?->preload($chunk);
            foreach (Contact::query()->whereIn('id', $chunk)->get() as $contact) {
                $at = SendSchedule::forContact($campaign, $workspace, $contact->getAttribute('country'), $contact->getAttribute('timezone'), self::hour($contact), $now);
                $from = $sender !== null ? $sender->pick($contact->id, (string) $template, true, 'campaign') : $account;
                $decision = $this->policy->check(new PolicyRequest($workspace, $contact, $channel, MessageKind::Marketing, 'campaign', $from, $at));
                if (! $decision->denied() && $campaign->isLate($decision->deferred() ? ($decision->until ?? $at) : $at)) {
                    $denied[PolicyDecision::TOO_LATE] = ($denied[PolicyDecision::TOO_LATE] ?? 0) + 1; // no alcanza antes de la hora límite
                } elseif ($decision->allowed()) {
                    $allowed++;
                    $firstSend = $firstSend === null || $at->lessThan($firstSend) ? $at : $firstSend;
                    $lastSend = $lastSend === null || $at->greaterThan($lastSend) ? $at : $lastSend;
                } elseif ($decision->deferred()) {
                    $deferred[(string) $decision->reason] = ($deferred[(string) $decision->reason] ?? 0) + 1;
                } else {
                    $denied[(string) $decision->reason] = ($denied[(string) $decision->reason] ?? 0) + 1;
                }
            }
        }
        $checked = count($ids);
        $scale = $checked > 0 ? $total / $checked : 0.0;
        $bucket = fn (array $counts): array => collect($counts)
            ->map(fn (int $n, string $reason) => ['reason' => $reason, 'label' => PolicyDecision::label($reason), 'count' => (int) round($n * $scale)])
            ->sortByDesc('count')->values()->all();

        return [
            'checked_at' => $now->toIso8601String(),
            'checked' => $checked,
            'estimated' => $estimated,
            // Con un número elegido que ya no está, lo dice `template_issues` (`WhatsAppApproval::NUMBER_GONE`).
            'channel_available' => ChannelAccount::defaultFor($channel) !== null,
            'will_send' => (int) round($allowed * $scale),
            'deferred' => $bucket($deferred),
            'excluded' => $bucket($denied),
            'excluded_total' => (int) round(array_sum($denied) * $scale),
            'first_send_at' => $firstSend?->toIso8601String(),
            'last_send_at' => $lastSend?->toIso8601String(),
            'allowed_ratio' => $checked > 0 ? ($allowed + array_sum($deferred)) / $checked : 0.0,
        ];
    }

    /**
     * Las plantillas de WhatsApp que Meta no aprobó (0.26.1, revisión E3): con una así cada envío quedaba
     * `template_error`. La revisión lo dice en palabras y `schedule` no aprueba la campaña. Vacío en los otros canales.
     *
     * @return list<array{variant: string, code: string, message: string, name: string|null}>
     */
    public static function templateIssues(Campaign $campaign): array
    {
        if ($campaign->channel !== Channel::WhatsApp->value) {
            return [];
        }
        $issues = [];
        foreach ($campaign->variantList() as $variant) {
            if ($variant['template_id'] === null) {
                continue;
            }
            $issue = WhatsAppApproval::issue((string) $campaign->workspace_id, $variant['template_id'], $campaign->channel_account_id);
            if ($issue !== null) {
                $issues[] = ['variant' => $variant['key']] + $issue;
            }
        }

        return $issues;
    }

    /**
     * Lo que impide dar el cupón único por persona (0.34.0, revisión de módulos M13): sin un sitio conectado no hay
     * quién lo cree, y un mensaje sin `{{ cupon.codigo }}` crearía cupones que nadie ve. `schedule` no aprueba con
     * ninguno de los dos. Vacío sin cupón.
     *
     * @return list<array{code: string, message: string, variants: list<string>}>
     */
    public static function couponIssues(Campaign $campaign): array
    {
        if (! CampaignCoupon::enabled($campaign)) {
            return [];
        }
        $issues = [];
        if (! CampaignCoupon::siteAvailable((string) $campaign->workspace_id)) {
            $issues[] = ['code' => 'no_site', 'message' => __('No hay una tienda conectada que cree los cupones: conéctala o quita el cupón de la campaña.'), 'variants' => []];
        }
        $missing = CampaignCoupon::variantsWithoutCode($campaign);
        if ($missing !== []) {
            $issues[] = ['code' => 'no_code', 'message' => __('El mensaje no muestra el código del cupón: agrégale el bloque «Cupón» (o la variable del código) o quita el cupón.'), 'variants' => $missing];
        }

        return $issues;
    }

    /**
     * Costo estimado: WhatsApp por país del contacto × tarifa de marketing; correo a la tarifa de Amazon SES solo si sale por
     * SES (0.81.0: con otro proveedor se dice que lo cobra él según su plan, sin inventar una cifra); SMS a la del proveedor de la cuenta por defecto por segmento (Twilio si no
     * tiene tabla propia; config `igr-messaging.costs`, `SmsRates`).
     * En la moneda del espacio de trabajo con la tasa del día (ExchangeRates); `fx` (revisión 2026-12) es la tasa y la
     * fuente que hay que citar junto a `total_local`, o null.
     *
     * @return array<string, mixed>
     */
    private function cost(Workspace $workspace, Campaign $campaign, float $sendRatio, int $reachable, CarbonImmutable $now): array
    {
        $byCountry = [];
        $totalUsd = 0.0;
        $missingRates = false;
        $smsProvider = $emailProvider = null;
        $recipients = (int) round($reachable * $sendRatio);
        if ($campaign->channel === 'whatsapp') {
            $rows = $this->audience->query($workspace, $campaign->audience ?? [])
                ->selectRaw("UPPER(COALESCE(NULLIF(c.country, ''), ?)) AS country, COUNT(*) AS n", [$workspace->country ?: 'CO'])
                ->groupBy('country')->get();
            $audienceTotal = max(1, (int) $rows->sum('n'));
            foreach ($rows as $row) {
                $count = (int) round(((int) $row->n) * $recipients / $audienceTotal);
                $rate = WaRateCard::rate((string) $row->country, 'marketing', $now);
                $missingRates = $missingRates || $rate === null;
                $usd = $count * ($rate ?? 0.0);
                $totalUsd += $usd;
                $byCountry[] = ['country' => (string) $row->country, 'recipients' => $count, 'rate_usd' => $rate, 'total_usd' => round($usd, 4)];
            }
        } elseif ($campaign->channel === 'email') {
            $emailProvider = self::provider($workspace, Channel::Email);
            $totalUsd = $emailProvider === 'ses' ? $recipients * (float) config('igr-messaging.costs.email_usd', self::EMAIL_RATE_USD) : 0.0;
        } elseif ($campaign->channel === 'sms') {
            // Un segmento por mensaje a la tarifa del proveedor de la cuenta de SMS por defecto (Twilio, Infobip o
            // BulkGate; 0.58.0, `SmsRates`) para el país del espacio de trabajo.
            $smsProvider = self::provider($workspace, Channel::Sms);
            $totalUsd = $recipients * SmsRates::usd($smsProvider, (string) ($workspace->country ?: 'CO'));
        }
        $currency = $workspace->currency ?: 'USD';
        // Tasa del día (ExchangeRates: la manual del superadmin, la automática o la última conocida).
        $fx = $this->fx->perUsd($currency, $now);
        $latest = WaRateCard::latestEffectiveFrom();

        return [
            'channel' => $campaign->channel,
            'recipients' => $recipients,
            'by_country' => $byCountry,
            'total_usd' => round($totalUsd, 4),
            'currency' => $currency,
            'total_local' => $fx !== null ? round($totalUsd * $fx, 2) : null,
            'fx' => $fx !== null ? $this->fx->conversionMeta(['USD'], $currency) : null,
            'rates_effective_from' => $latest?->toDateString(),
            'rates_stale' => $campaign->channel === 'whatsapp' && WaRateCard::isStale($now),
            'missing_rates' => $missingRates,
            // Cobrado por el proveedor del negocio según su plan: no hay una cifra que mostrar, ni siquiera un cero.
            'unpriced' => $campaign->channel === 'email' && $emailProvider !== 'ses',
            'note' => match ($campaign->channel) {
                'whatsapp' => __('Meta cobra cada mensaje entregado directamente a tu cuenta de WhatsApp Business.'),
                'email' => match (true) {
                    $emailProvider === 'ses' => __('Estimado con la tarifa de Amazon SES.'),
                    $emailProvider === 'smtp' => __('Sale por tu propio servidor de correo: el costo depende del plan que tengas allí.'),
                    ApiEmailProviders::is($emailProvider) => __('Lo cobra :provider según el plan que tienes con ellos.', ['provider' => ApiEmailProviders::name((string) $emailProvider)]),
                    default => __('Conecta tu correo en Canales para saber quién lo cobra.'),
                },
                default => SmsRates::hasTable($smsProvider)
                    ? __('Estimado con la tarifa de lista de tu proveedor de SMS por mensaje de un segmento; puede cobrar distinto según la red y tus descuentos.')
                    : __('Estimado con la tarifa de Twilio por mensaje de un segmento; tu proveedor puede cobrar distinto.'),
            },
        ];
    }

    /** El proveedor de la cuenta que usaría la campaña (la activa por defecto del canal), o null. */
    private static function provider(Workspace $workspace, Channel $channel): ?string
    {
        $provider = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('channel', $channel->value)
            ->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->value('provider');

        return is_string($provider) ? $provider : null;
    }

    public static function hour(Contact $contact): ?int
    {
        $hour = $contact->getAttribute('preferred_hour');

        return $hour === null ? null : (int) $hour;
    }
}
