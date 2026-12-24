<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Insights\Support\Impact;
use App\Domain\Intelligence\Insights\Support\InsightActions;
use App\Domain\Intelligence\Insights\Support\Term;
use App\Domain\Measurement\AdVisits\AdVisitsConclusion;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/**
 * #30 Un anuncio trae a cada persona que llega a su cita por mucho menos que otro (0.94.0, docs/diseno/para-la-agencia.md §4). Es la misma
 * conclusión de «Del anuncio a la venta» en los últimos 30 días (`AdVisitsConclusion`): los dos con diez citas o más y al menos el doble de
 * diferencia, aunque llegaran todas las que faltan. Dinero en juego = las personas que llegaron por el caro × lo que costó de más cada una; si
 * no ha llegado nadie, lo que se gastó en él. La acción lleva a la cuenta de anuncios: la app no cambia presupuestos.
 */
final class AdCostPerVisitDetector implements Detector
{
    private const DAYS = 30;

    /** Desde cuántas veces más caro es un problema y no solo una oportunidad. */
    private const ALARMING = 3;

    public function __construct(private readonly AdVisitsReport $report) {}

    public function key(): string
    {
        return 'ad_cost_per_visit';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        if (! AdVisitsReport::applies($workspace)) {
            return [];
        }
        $to = $now->setTimezone($workspace->timezone ?: 'America/Bogota')->startOfDay()->addDay();
        $from = $to->subDays(self::DAYS);
        $found = $this->report->handle($workspace, $from, $to)['conclusion'];
        if ($found === null) {
            return [];
        }
        ['best' => $best, 'worst' => $worst] = $found;
        [$cheap, $dear, $currency] = [AdVisitsConclusion::name($best), AdVisitsConclusion::name($worst), (string) $workspace->currency];
        $extra = $worst['cost'] !== null ? Decimal::sub($worst['cost'], (string) $best['cost']) : null;
        $impact = $extra !== null
            ? Impact::of(new Term(__('personas que llegaron por «:ad»', ['ad' => $dear]), $worst['arrived'], 'count'), new Term(__('de más por cada una'), (float) $extra, 'money'))
            : Impact::of(new Term(__('gastados en «:ad»', ['ad' => $dear]), (float) $worst['spend'], 'money'));
        $title = match (true) {
            $worst['cost'] !== null => __('«:worst» te cuesta :high por cada persona que llega a su cita; «:best», :low',
                ['worst' => $dear, 'best' => $cheap, 'high' => Money::format($worst['cost'], $currency), 'low' => Money::format($best['cost'], $currency)]),
            $worst['arrived'] === 0 => __('«:worst» llevó :n citas y todavía no ha llegado nadie', ['worst' => $dear, 'n' => Money::number($worst['visits'])]),
            default => __('De las :n citas que llevó «:worst» han llegado :arrived', ['worst' => $dear, 'n' => Money::number($worst['visits']), 'arrived' => Money::number($worst['arrived'])]),
        };

        return [new InsightCandidate(
            fingerprint: $worst['platform'].':'.($worst['id'] ?? md5($dear)),
            severity: $worst['cost'] === null || (float) $worst['cost'] >= self::ALARMING * (float) $best['cost'] ? 'warning' : 'opportunity',
            title: $title,
            facts: ['campaigns' => array_map(fn (array $side): array => ['campaign' => AdVisitsConclusion::name($side), 'platform' => $side['platform'], 'spend' => (float) $side['spend'],
                'visits' => $side['visits'], 'arrived' => $side['arrived'], 'cost_per_arrival' => $side['cost'] !== null ? (float) $side['cost'] : null], [$best, $worst]), 'window_days' => self::DAYS],
            assumptions: [$extra !== null
                ? __('Estimación: :formula. Es lo que te habrías ahorrado si cada una hubiera costado lo mismo que con «:ad»; con más presupuesto, ese anuncio puede costar más.',
                    ['formula' => $impact->text($currency), 'ad' => $cheap])
                : __('Es lo que gastaste en ese anuncio en :days días. Antes de pausarlo revisa a quién le sale y qué promete.', ['days' => self::DAYS])],
            action: $this->action($worst['platform']),
            periodStart: $from->toDateString(),
            periodEnd: $to->subDay()->toDateString(),
            formula: $impact,
        )];
    }

    /** @return array{label: string, url: string, kind: string, also?: array{label: string, to: string}} */
    private function action(string $platform): array
    {
        $account = $platform === 'meta' ? preg_replace('/\D/', '', (string) AdDestination::query()->where('platform', 'meta')->whereNotNull('spend_account')->first()?->spend_account) : '';

        return InsightActions::external(__('Abrir tus anuncios en :network', ['network' => __('insight.platform.'.$platform)]), match ($platform) {
            'google' => 'https://ads.google.com/aw/campaigns',
            'tiktok' => 'https://ads.tiktok.com/',
            'linkedin' => 'https://www.linkedin.com/campaignmanager',
            default => 'https://adsmanager.facebook.com/adsmanager/manage/campaigns'.($account !== '' ? '?act='.$account : ''),
        }, ['label' => __('Ver cada anuncio'), 'to' => 'medicion?tab=ventas']);
    }
}
