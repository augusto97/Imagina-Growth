<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Facts;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\PaceForecast;
use App\Domain\Campaigns\Support\SendWindowExplainer;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * La copia de lo que alguien ve al aprobar una campaña (0.94.0): se guarda con el pedido, así la página, el recordatorio y la prueba dicen lo
 * mismo aunque después cambien la campaña, el grupo o el negocio. No lleva a ninguna persona de la lista, ni el nombre interno de la campaña.
 *
 * Son los datos; en palabras los dice `SeenWords`. Necesita la revisión (`ReviewCampaign`) hecha.
 */
final class SeenCopy
{
    /** Con qué se reconoce una campaña sin su nombre interno: el asunto o las primeras palabras. */
    private const TITLE = 70;

    public function __construct(private readonly MessagePreview $preview, private readonly PaceForecast $forecast) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, Campaign $campaign, CampaignFacts $facts, ?CarbonImmutable $now = null): array
    {
        $sample = MessagePreview::sample($workspace, $campaign);
        $versions = [];
        foreach (CampaignFacts::versions($campaign) as $variant) {
            $message = $facts->messages[$variant['key']] ?? null;
            $versions[] = ['key' => $variant['key'], 'weight' => $variant['weight'], 'message' => $message === null ? null : $this->preview->handle($workspace, $message, $sample)];
        }
        $check = (array) $campaign->compliance_check;

        return [
            'parts' => $facts->parts,
            'channel' => $campaign->channel,
            'title' => self::title($versions[0]['message'] ?? null),
            'versions' => $versions,
            'test' => count($campaign->variantList()) > 1 ? ['sample_pct' => (int) ($campaign->ab_config['sample_pct'] ?? 20), 'metric' => (string) ($campaign->ab_config['metric'] ?? 'clicks'), 'wait_hours' => (int) ($campaign->ab_config['wait_hours'] ?? 4)] : null,
            'sender' => $facts->sender,
            'audience' => self::audience($campaign),
            'people' => isset($check['will_receive']) ? (int) $check['will_receive'] : null,
            'control' => (int) ($check['holdout'] ?? 0),
            'cost' => self::cost((array) $campaign->cost_estimate),
            'coupon' => CampaignFacts::coupon($campaign),
            'currency' => $workspace->currency ?: 'COP',
            'when' => $this->when($workspace, $campaign, $check, $now ?? CarbonImmutable::now()),
        ];
    }

    /** @param array<string, mixed>|null $message */
    private static function title(?array $message): string
    {
        $words = trim((string) ($message['subject'] ?? ''));
        if ($words === '') {
            $words = (string) preg_replace('/\s+/u', ' ', (string) preg_replace('/(?<![\w])[*_~](?=\S)|(?<=\S)[*_~](?![\w])/u', '', (string) ($message['text'] ?? '')));
        }

        return Str::limit(trim($words), self::TITLE, '…', preserveWords: true);
    }

    /** @return array<string, mixed> los grupos por su nombre y su descripción, y las reglas */
    private static function audience(Campaign $campaign): array
    {
        $audience = AudienceQuery::normalize($campaign->audience ?? []);
        $names = Segment::query()->whereIn('id', AudienceQuery::segmentIds($campaign->audience ?? []))->get(['id', 'name', 'description'])->keyBy('id');
        $groups = fn (array $ids): array => array_values(array_filter(array_map(function (string $id) use ($names): ?array {
            $row = $names->get((string) PrefixedId::decode(Segment::ID_PREFIX, $id));

            // De la descripción, la primera frase: lo que sigue suele ser para quien arma la campaña («Ideal para…»).
            return $row === null ? null : ['name' => (string) $row->name, 'about' => (preg_split('/(?<=[.!?])\s+(?=\p{Lu})/u', trim((string) $row->description), 2) ?: [''])[0] ?: null];
        }, $ids)));

        return ['all' => $audience['all_contacts'], 'include' => $audience['all_contacts'] ? [] : $groups($audience['segments_include']), 'exclude' => $groups($audience['segments_exclude']),
            'only' => $audience['rules_include'], 'without' => $audience['rules_exclude']];
    }

    /**
     * @param  array<string, mixed>  $cost  `ReviewCampaign::cost`
     * @return array<string, mixed>|null
     */
    private static function cost(array $cost): ?array
    {
        if ($cost === []) {
            return null;
        }
        $local = is_numeric($cost['total_local'] ?? null);

        return [
            'amount' => (float) ($local ? $cost['total_local'] : ($cost['total_usd'] ?? 0)),
            'currency' => $local ? (string) $cost['currency'] : 'USD',
            'usd' => (float) ($cost['total_usd'] ?? 0),
            'unpriced' => (bool) ($cost['unpriced'] ?? false),
            'missing' => (bool) ($cost['missing_rates'] ?? false),
            'note' => (string) ($cost['note'] ?? ''),
        ];
    }

    /**
     * Cuándo pidieron que saliera y cuándo sale de verdad: un domingo, un festivo o fuera de horario la ley lo mueve. Por tandas, cuándo termina
     * lo dice la misma cuenta que ve el equipo, que ya trae lo que el número deja mandar por día.
     *
     * @param  array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function when(Workspace $workspace, Campaign $campaign, array $check, CarbonImmutable $now): array
    {
        $at = $campaign->send_mode === 'now' ? null : $campaign->send_at;
        $explained = SendWindowExplainer::explain($workspace, $campaign->send_mode, $at === null ? null : CarbonImmutable::instance($at), $now);
        $spread = is_array($check['meta_limit'] ?? null) && ($check['meta_limit']['spread'] ?? false) ? $check['meta_limit'] : ($check['warmup'] ?? null);
        $paced = $this->forecast->handle($workspace, $campaign, null, $now);

        return [
            'mode' => $campaign->send_mode,
            'at' => $at?->copy()->utc()->toIso8601ZuluString(),
            'leaves_at' => $at === null ? null : CarbonImmutable::parse($explained['sends_at'])->utc()->toIso8601ZuluString(),
            'why' => $at !== null && $explained['moved'] ? $explained['reason'] : null,
            'holiday' => $explained['holiday'],
            'first_at' => $explained['per_contact'] && $paced === null ? ($check['first_send_at'] ?? null) : null,
            'last_at' => $explained['per_contact'] && $paced === null ? ($check['last_send_at'] ?? null) : null,
            'until' => $campaign->send_until?->copy()->utc()->toIso8601ZuluString(),
            'daily_cap' => $campaign->daily_cap,
            'pace' => CampaignFacts::pace($campaign),
            // Con fecha, la hora de la última tanda; «apenas se apruebe» depende de cuándo sea: cuántos días tarda.
            'ends_at' => $at !== null && $paced !== null && $paced['batches'] > 1 ? $paced['ends_at'] : null,
            'days' => $paced !== null ? ($at === null ? self::days($paced, $explained['timezone']) : null) : (is_array($spread) && isset($spread['days']) ? (int) $spread['days'] : null),
            'country' => $explained['country'],
            'timezone' => $explained['timezone'],
        ];
    }

    /**
     * En cuántos días terminan de salir las tandas; null si caben en una.
     *
     * @param  array{batches: int, starts_at: string|null, ends_at: string|null, ...}  $forecast
     */
    private static function days(array $forecast, string $timezone): ?int
    {
        if ($forecast['batches'] < 2 || $forecast['starts_at'] === null || $forecast['ends_at'] === null) {
            return null;
        }
        $day = fn (string $at): CarbonImmutable => CarbonImmutable::parse($at)->setTimezone($timezone)->startOfDay();

        return (int) round($day($forecast['starts_at'])->diffInDays($day($forecast['ends_at']))) + 1;
    }
}
