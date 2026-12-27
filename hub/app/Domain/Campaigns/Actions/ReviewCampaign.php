<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\PaceAudience;
use App\Domain\Campaigns\Pace\PaceForecast;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\DailyRoom;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\CouponSplit;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Messaging\Support\SmsRates;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Templates\Support\WithoutCoupon;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Paso 5 del asistente (modulos.md M10): cuántos recibirán la campaña, cuánto
 * costará y quiénes quedan fuera y por qué, antes de aprobarla.
 *
 * La revisión de cumplimiento usa SendPolicy::check (sin reservar cupos) a la
 * hora planeada de cada contacto. Con audiencias grandes revisa una muestra
 * aleatoria de SAMPLE contactos y extrapola (`estimated: true`).
 *
 * Si la campaña da un cupón, dice también cuántos de los que la reciben compran sin descuento (0.94.0, `WithoutCoupon\CouponSplit`).
 */
final class ReviewCampaign
{
    public const SAMPLE = 3000;

    /** Minutos que una revisión sirve para aprobar sin hacerla otra vez (0.84.0): es la que la persona acaba de ver. */
    public const RECENT_MINUTES = 10;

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

        ['compliance' => $compliance, 'countries' => $countries, 'split' => $split] = $this->compliance($workspace, $campaign, $total, $now);
        $rule = $split === null ? null : CouponNeed::rule($campaign);
        $compliance['coupon_split'] = $rule === null ? null
            : $split?->result($rule, $compliance['will_receive'], (string) ($workspace->currency ?: 'COP'), $compliance['estimated'], CouponNeed::enabled($campaign));
        if ($campaign->pace !== null && $campaign->send_until !== null) {
            // Por tandas y con hora límite (0.93.0): quienes no alcanzan no la reciben, y las cifras y el costo lo dicen.
            $audience = PaceAudience::reviewed($workspace, $campaign, $compliance, $now);
            $compliance = self::leaveOut($compliance, app(PaceForecast::class)->handle($workspace, $campaign, null, $now, $audience)['left_out'] ?? 0);
            $countries = self::scale($countries, $compliance['will_receive']);
        }
        if ($rule !== null && is_array($compliance['coupon_split'])) {
            // Con el cupón solo para quien lo necesita, el mensaje de los demás puede seguir hablando del descuento: se avisa y se corrige.
            $compliance['coupon_split'] = CouponSplit::with(['people' => $compliance['will_receive'], 'still_talks' => self::stillTalks($campaign)] + $compliance['coupon_split'], $rule);
        }
        $receives = $compliance['will_receive'];
        $cost = $this->cost($workspace, $campaign, $receives, $countries, $now);
        $compliance['audience'] = $total;
        $compliance['template_issues'] = self::templateIssues($campaign);
        $compliance['coupon_issues'] = self::couponIssues($campaign);
        $compliance['message_issues'] = self::messageIssues($workspace, $campaign);
        // Dominio de correo nuevo (0.75.0): cuántos días tomará con el tope de cada día.
        $account = DailyRoom::account($campaign);
        $compliance['warmup'] = $account === null ? null : SendCaps::warmupPlan($account, $receives,
            CarbonImmutable::instance($campaign->send_at ?? $now), (string) ($workspace->country ?: 'CO'), $workspace->timezone);
        $compliance['meta_limit'] = self::metaLimit($campaign, $account, $receives);

        self::store($campaign, $cost, $compliance);

        return ['cost' => $cost, 'compliance' => $compliance];
    }

    /** ¿La revisión guardada es de lo que hay ahora y de hace poco? Editar la campaña la borra, así que solo falta mirar la hora. */
    public static function isRecent(Campaign $campaign): bool
    {
        $at = $campaign->compliance_check['checked_at'] ?? null;

        return is_string($at) && CarbonImmutable::parse($at)->greaterThan(CarbonImmutable::now()->subMinutes(self::RECENT_MINUTES));
    }

    /**
     * Guarda la revisión solo si la campaña sigue igual (0.84.0): con una audiencia grande tarda varios segundos, y la que se editó
     * mientras tanto no puede quedar con las cifras de antes.
     *
     * @param  array<string, mixed>  $cost
     * @param  array<string, mixed>  $compliance
     */
    private static function store(Campaign $campaign, array $cost, array $compliance): void
    {
        DB::transaction(function () use ($campaign, $cost, $compliance): void {
            $current = Campaign::query()->lockForUpdate()->find($campaign->id);
            if ($current !== null && self::reviewed($current) === self::reviewed($campaign)) {
                $current->forceFill(['cost_estimate' => $cost, 'compliance_check' => $compliance])->save();
            }
        });
        $campaign->refresh();
    }

    /** Lo que mira la revisión: a quién, qué, por dónde y cuándo. */
    private static function reviewed(Campaign $campaign): string
    {
        return (string) json_encode($campaign->only(['channel', 'channel_account_id', 'audience', 'template_id', 'variants', 'holdout_pct', 'coupon', 'coupon_need', 'send_at', 'send_mode', 'send_until', 'daily_cap', 'pace']));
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
        $limit = DailyRoom::ofNumber($account);
        if ($limit === null || ($recipients <= $limit && $campaign->daily_cap === null)) {
            return null;
        }
        $perDay = $campaign->daily_cap ?? DailyRoom::share($limit);

        return ['limit' => $limit, 'recipients' => $recipients, 'per_day' => $perDay, 'days' => max(1, (int) ceil($recipients / $perDay)), 'spread' => $campaign->daily_cap !== null];
    }

    /**
     * Lo que le falta al mensaje de cada variante para poder enviarse (0.78.0): un correo sin asunto o vacío, un SMS sin cómo
     * darse de baja, un dato sin llenar en WhatsApp. `schedule` no aprueba la campaña con ninguno. Con el cupón solo para quien lo
     * necesita (0.94.0), el mensaje sin cupón (`plain`) se revisa igual y no puede mostrar el código.
     *
     * @return list<array{variant: string, code: string, message: string}>
     */
    public static function messageIssues(Workspace $workspace, Campaign $campaign): array
    {
        $issues = [];
        foreach (CouponNeed::versions($campaign) as $variant) {
            $template = $variant['template_id'] !== null ? Template::query()->find($variant['template_id']) : null;
            if ($template === null) {
                if ($variant['key'] === CouponNeed::PLAIN) {
                    $issues[] = ['variant' => $variant['key'], 'code' => 'no_message', 'message' => __('Falta el mensaje sin cupón: escríbelo en el paso «Tu mensaje».')];
                }

                continue;
            }
            foreach (TemplateChecks::blockers($template, $workspace) as $check) {
                $issues[] = ['variant' => $variant['key'], 'code' => $check['code'], 'message' => $check['message']];
            }
            if (($missing = self::missingData($template, $campaign, $variant['key'] === CouponNeed::PLAIN)) !== null) {
                $issues[] = ['variant' => $variant['key'], 'code' => 'data_missing', 'message' => $missing];
            }
        }

        return $issues;
    }

    /**
     * El mensaje muestra algo que una campaña no tiene (0.84.0): a todas las personas les salía vacío y WhatsApp no acepta datos
     * vacíos, así que la campaña no le llegaba a nadie. El cupón sí lo puede dar la campaña, menos al mensaje sin cupón (`$plain`).
     */
    private static function missingData(Template $template, Campaign $campaign, bool $plain = false): ?string
    {
        $needs = TemplateNeeds::of($template)['needs'];
        $other = array_values(array_diff($needs, ['cupon']));

        return match (true) {
            $other !== [] => (string) __('Este mensaje necesita :data, y una campaña no lo tiene: a todas las personas les saldría vacío. Elige otro mensaje, o quita ese dato.', ['data' => TemplateNeeds::words($other)]),
            $needs !== [] && $plain => (string) __('El mensaje sin cupón todavía muestra datos del cupón y saldrían vacíos: quítalos.'),
            $needs !== [] && ! CampaignCoupon::enabled($campaign) => (string) __('El mensaje muestra un cupón y la campaña no da ninguno: enciende «Dar un cupón único a cada persona» en el paso «Tu mensaje» o quita el código.'),
            default => null,
        };
    }

    /** ¿El mensaje sin cupón todavía habla del descuento? No impide mandarla: quien lo recibe preguntaría por un descuento que no tiene. */
    private static function stillTalks(Campaign $campaign): bool
    {
        $id = CouponNeed::templateId($campaign);
        $message = $id !== null ? Template::query()->find($id) : null;

        return $message !== null && WithoutCoupon::leftIn($message, ($campaign->coupon['kind'] ?? null) === 'free_shipping');
    }

    /**
     * Qué pasa con cada persona elegida (0.84.0, las cifras suman): la recibe a la hora planeada (`will_send`) o más tarde
     * (`deferred`), queda fuera (`excluded`) o está en el grupo de control (`holdout`, el mismo sorteo que al enviar).
     *
     * @return array{compliance: array<string, mixed>, countries: array<string, int>, split: CouponSplit|null} `countries`: quienes la
     *                                                                                                         reciben, por país; `split`: cómo compran, si hay cupón
     */
    private function compliance(Workspace $workspace, Campaign $campaign, int $total, CarbonImmutable $now): array
    {
        $channel = Channel::from($campaign->channel);
        $account = DailyRoom::account($campaign);
        // En automático, cada persona se revisa con el número que de verdad le va a escribir (0.77.0): su calidad manda.
        $template = $channel === Channel::WhatsApp && $campaign->channel_account_id === null ? $campaign->variantList()[0]['template_id'] : null;
        $sender = $template !== null ? new WhatsAppSender($workspace->id) : null;
        $query = $this->audience->query($workspace, $campaign->audience ?? [])->select('c.id');
        $estimated = $total > self::SAMPLE;
        $ids = $estimated
            ? $query->inRandomOrder()->limit(self::SAMPLE)->pluck('c.id')->all()
            : $query->pluck('c.id')->all();

        $tally = ['send:' => 0, 'holdout:' => 0]; // «out:motivo» y «later:motivo», los demás
        $countries = [];
        $waves = []; // de dónde son y desde cuándo les puede llegar, para la cuenta de cuándo termina (0.93.0, `Pace\PaceForecast`)
        $split = CampaignCoupon::enabled($campaign) ? new CouponSplit($workspace->id, $campaign->coupon ?? [], $now) : null;
        $firstSend = null;
        $lastSend = null;
        foreach (array_chunk(array_values(array_map(strval(...), $ids)), 500) as $chunk) {
            $sender?->preload($chunk);
            $receive = [];
            foreach (Contact::query()->whereIn('id', $chunk)->get() as $contact) {
                if (CampaignSender::inHoldout($campaign, $contact->id)) {
                    $tally['holdout:']++;

                    continue;
                }
                $at = SendSchedule::forContact($campaign, $workspace, $contact->getAttribute('country'), $contact->getAttribute('timezone'), self::hour($contact), $now);
                $from = $sender !== null ? $sender->pick($contact->id, (string) $template, true, 'campaign') : $account;
                $decision = $this->policy->check(new PolicyRequest($workspace, $contact, $channel, MessageKind::Marketing, 'campaign', $from, $at));
                $late = ! $decision->denied() && $campaign->isLate($decision->deferred() ? ($decision->until ?? $at) : $at);
                $key = match (true) {
                    $late => 'out:'.PolicyDecision::TOO_LATE, // no alcanza antes de la hora límite
                    $decision->denied() => 'out:'.$decision->reason,
                    $decision->deferred() => 'later:'.$decision->reason,
                    default => 'send:',
                };
                $tally[$key] = ($tally[$key] ?? 0) + 1;
                if (str_starts_with($key, 'out:')) {
                    continue;
                }
                $receive[] = $contact->id;
                $country = strtoupper((string) ($contact->getAttribute('country') ?: ($workspace->country ?: 'CO')));
                $countries[$country] = ($countries[$country] ?? 0) + 1;
                $wave = $country.'|'.$contact->getAttribute('timezone').'|'.PaceAudience::moment($decision->deferred() ? ($decision->until ?? $at) : $at, $now);
                $waves[$wave] = ($waves[$wave] ?? 0) + 1;
                if ($key === 'send:') {
                    $firstSend = $firstSend === null || $at->lessThan($firstSend) ? $at : $firstSend;
                    $lastSend = $lastSend === null || $at->greaterThan($lastSend) ? $at : $lastSend;
                }
            }
            $split?->add($receive);
        }
        $people = self::scale($tally, $estimated ? $total : array_sum($tally));
        $bucket = fn (string $kind): array => collect($people)
            ->filter(fn (int $n, string $key) => $n > 0 && str_starts_with($key, $kind))
            ->map(fn (int $n, string $key) => ['reason' => $reason = substr($key, strlen($kind)), 'label' => PolicyDecision::label($reason), 'count' => $n])
            ->sortByDesc('count')->values()->all();
        $excluded = $bucket('out:');
        $deferred = $bucket('later:');
        $later = (int) array_sum(array_column($deferred, 'count'));

        return [
            'countries' => self::scale($countries, $people['send:'] + $later),
            'split' => $split,
            'compliance' => [
                'checked_at' => $now->toIso8601String(),
                'checked' => count($ids),
                'estimated' => $estimated,
                // Con un número elegido que ya no está, lo dice `template_issues` (`WhatsAppApproval::NUMBER_GONE`).
                'channel_available' => ChannelAccount::defaultFor($channel) !== null,
                'will_receive' => $people['send:'] + $later,
                'will_send' => $people['send:'],
                'deferred' => $deferred,
                'deferred_total' => $later,
                'excluded' => $excluded,
                'excluded_total' => (int) array_sum(array_column($excluded, 'count')),
                'holdout' => $people['holdout:'],
                'first_send_at' => $firstSend?->toIso8601String(),
                'last_send_at' => $lastSend?->toIso8601String(),
                'waves' => self::scale($waves, $people['send:'] + $later),
            ],
        ];
    }

    /**
     * Los que no alcanzan a recibirla antes de la hora límite por ir en tandas (0.93.0): salen de los que la reciben —primero los que
     * ya iban más tarde— y quedan fuera con ese motivo, así las cifras siguen sumando. `paced_out` recuerda cuántos son: al cambiar el
     * ritmo de una que ya sale (`CampaignPace::change`) vuelven a contar antes de sacar a los que no alcanzan con el nuevo.
     *
     * @param  array<string, mixed>  $compliance
     * @return array<string, mixed>
     */
    public static function leaveOut(array $compliance, int $people): array
    {
        $excluded = array_column((array) ($compliance['excluded'] ?? []), null, 'reason');
        $late = PolicyDecision::TOO_LATE;
        $before = (int) ($compliance['paced_out'] ?? 0);
        $compliance['will_send'] += $before;
        $compliance['will_receive'] += $before;
        $people = min($people, (int) $compliance['will_receive']);
        $compliance['paced_out'] = $people;
        $left = $people;
        foreach ($compliance['deferred'] as $i => $row) {
            $n = min($left, (int) $row['count']);
            $compliance['deferred'][$i]['count'] = (int) $row['count'] - $n;
            $left -= $n;
        }
        $compliance['deferred'] = array_values(array_filter($compliance['deferred'], fn (array $row): bool => $row['count'] > 0));
        $compliance['deferred_total'] = (int) array_sum(array_column($compliance['deferred'], 'count'));
        $compliance['will_send'] -= $left;
        $compliance['will_receive'] -= $people;
        $excluded[$late] = ['reason' => $late, 'label' => PolicyDecision::label($late), 'count' => $people - $before + (int) ($excluded[$late]['count'] ?? 0)];
        $compliance['excluded'] = collect(array_values($excluded))->filter(fn (array $row): bool => (int) $row['count'] > 0)->sortByDesc('count')->values()->all();
        $compliance['excluded_total'] = (int) array_sum(array_column($compliance['excluded'], 'count'));

        return $compliance;
    }

    /**
     * De la muestra a todas las personas sin que la suma se corra: lo que falta por el redondeo va a los de mayor resto.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    public static function scale(array $counts, int $total): array
    {
        $checked = array_sum($counts);
        if ($checked === 0 || $checked === $total) {
            return $counts;
        }
        $exact = array_map(fn (int $n): float => $n * $total / $checked, $counts);
        $scaled = array_map(fn (float $n): int => (int) floor($n), $exact);
        $rest = [];
        foreach ($exact as $key => $n) {
            $rest[$key] = $n - $scaled[$key];
        }
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $total - array_sum($scaled)) as $key) {
            $scaled[$key]++;
        }

        return $scaled;
    }

    /**
     * Las plantillas de WhatsApp que Meta no aprobó (0.26.1, revisión E3): con una así cada envío quedaba
     * `template_error`. La revisión lo dice en palabras y `schedule` no aprueba la campaña. Vacío en los otros canales.
     *
     * Con `$all`, también la del mensaje sin cupón (0.94.0), salvo que se haya elegido enviar ya a los del cupón mientras Meta la aprueba.
     *
     * @return list<array{variant: string, code: string, message: string, name: string|null}>
     */
    public static function templateIssues(Campaign $campaign, bool $all = true): array
    {
        if ($campaign->channel !== Channel::WhatsApp->value) {
            return [];
        }
        $issues = [];
        foreach ($all && ! CouponNeed::later($campaign) ? CouponNeed::versions($campaign) : $campaign->variantList() as $variant) {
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
     * fuente que hay que citar junto a `total_local`, o null. Solo cuentan quienes la reciben, cada uno en su país (0.84.0).
     *
     * @param  array<string, int>  $countries
     * @return array<string, mixed>
     */
    private function cost(Workspace $workspace, Campaign $campaign, int $recipients, array $countries, CarbonImmutable $now): array
    {
        $byCountry = [];
        $totalUsd = 0.0;
        $missingRates = false;
        $smsProvider = $emailProvider = null;
        if ($campaign->channel === 'whatsapp') {
            arsort($countries);
            // La tarifa del día en que sale (0.94.0): Meta las cambia cada trimestre, y quien aprueba ve lo que va a costar.
            $at = $campaign->send_mode !== 'now' && $campaign->send_at !== null ? CarbonImmutable::instance($campaign->send_at)->max($now) : $now;
            foreach ($countries as $country => $count) {
                $rate = WaRateCard::rate((string) $country, 'marketing', $at);
                $missingRates = $missingRates || $rate === null;
                $usd = $count * ($rate ?? 0.0);
                $totalUsd += $usd;
                $byCountry[] = ['country' => (string) $country, 'recipients' => $count, 'rate_usd' => $rate, 'total_usd' => round($usd, 4)];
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
        $latest = WaRateCard::latestEffectiveFrom($now);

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
                    default => __('Conecta tu correo en Conexiones para saber quién lo cobra.'),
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
        $provider = ChannelAccount::withoutWorkspaceScope()->sends()->where('workspace_id', $workspace->id)->where('channel', $channel->value)
            ->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->value('provider');

        return is_string($provider) ? $provider : null;
    }

    public static function hour(Contact $contact): ?int
    {
        $hour = $contact->getAttribute('preferred_hour');

        return $hour === null ? null : (int) $hour;
    }
}
