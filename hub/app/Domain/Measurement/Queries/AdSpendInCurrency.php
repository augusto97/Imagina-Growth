<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Queries;

use App\Domain\Measurement\AdSpend\ImportAdSpend;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Models\AdSpendDaily;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

/**
 * El gasto en anuncios en la moneda del negocio y si alcanza para calcular el retorno (0.75.0). Es **la** regla de los
 * tableros que dividen ventas entre gasto (Canales, Rentabilidad y «Chats y ventas»): cada día con su tasa o la última
 * anterior (`ExchangeRates::rate`), nada si falta alguna, y el periodo cubierto solo si hay gasto importado de todos sus
 * días. Un negocio con dos cuentas de la misma red está cubierto cuando lo están las dos.
 */
final class AdSpendInCurrency
{
    public function __construct(private readonly ExchangeRates $rates, private readonly ImportAdSpend $import) {}

    /**
     * El gasto de cada red en el periodo (fechas incluidas). `spend` es null si falta la tasa de algún día; `ratio` dice si
     * se puede dividir entre él. `notes` son las redes con el periodo sin cubrir.
     *
     * @return array{platforms: array<string, array{spend: float|null, ratio: bool}>, missing_rate: bool, notes: list<array{platform: string, since: string|null, until: string|null, filling: bool}>,
     *     fx: array{currency: string, fx: array{rate: float|null, date: string|null, source: string|null, manual: bool, stale: bool}, attribution_url: string|null}|null}
     */
    public function byPlatform(Workspace $workspace, string $from, string $to): array
    {
        $coverage = $this->coverage($workspace, $from, $to);
        $platforms = [];
        $currencies = [];
        $missing = false;
        foreach (AdSpendDaily::query()->where('workspace_id', $workspace->id)->whereBetween('date', [$from, $to])
            ->groupBy('platform', 'currency', 'date')->selectRaw('platform, currency, date, SUM(spend) AS spend')->get() as $r) {
            $platform = (string) $r->platform;
            $currencies[strtoupper((string) $r->currency)] = true;
            $amount = $this->convert($workspace, (float) $r->getAttribute('spend'), (string) $r->currency, (string) $r->getRawOriginal('date'));
            $sum = array_key_exists($platform, $platforms) ? $platforms[$platform]['spend'] : 0.0;
            $missing = $missing || $amount === null;
            $platforms[$platform] = ['spend' => $sum === null || $amount === null ? null : $sum + $amount, 'ratio' => false];
        }
        foreach ($platforms as $platform => $row) {
            $platforms[$platform]['ratio'] = $row['spend'] !== null && $row['spend'] > 0 && ($coverage[$platform]['complete'] ?? false);
        }

        return [
            'platforms' => $platforms,
            'missing_rate' => $missing,
            'notes' => self::notes($coverage),
            'fx' => $this->rates->conversionMeta(array_map('strval', array_keys($currencies)), $this->currency($workspace)),
        ];
    }

    /** Un gasto en la moneda del negocio con la tasa de su día; null si a esa fecha no había tasa. */
    public function convert(Workspace $workspace, float $amount, string $currency, string $date): ?float
    {
        $rate = $this->rates->rate($currency, $this->currency($workspace), substr($date, 0, 10));

        return $rate === null ? null : $amount * $rate;
    }

    /**
     * Desde y hasta qué día hay gasto de cada red, y si cubre el periodo. Sin una cuenta activa (se desconectó) valen los
     * días que quedaron guardados. Falta el último día hasta la importación de la madrugada: una noche de retraso no cuenta.
     *
     * @return array<string, array{platform: string, since: string|null, until: string|null, filling: bool, complete: bool}>
     */
    public function coverage(Workspace $workspace, string $from, string $to): array
    {
        $yesterday = CarbonImmutable::yesterday();
        $last = min($to, $yesterday->toDateString());
        $out = [];
        foreach (AdDestination::query()->where('workspace_id', $workspace->id)->where('status', 'active')->get() as $d) {
            if (! $this->import->supports($d)) {
                continue;
            }
            $platform = $d->platform->value;
            $row = $out[$platform] ?? ['since' => '', 'until' => '9999-12-31', 'filling' => false];
            $since = $d->spend_from?->toDateString();
            $until = $d->spend_through?->toDateString();
            $out[$platform] = [
                'since' => $since === null || $row['since'] === null ? null : max($since, $row['since']),
                'until' => $until === null || $row['until'] === null ? null : min($until, $row['until']),
                'filling' => $row['filling'] || ($d->spend_filled_at === null && $d->spend_error === null),
            ];
        }
        foreach (AdSpendDaily::query()->where('workspace_id', $workspace->id)->whereNotIn('platform', array_keys($out))
            ->groupBy('platform')->selectRaw('platform, MIN(date) AS since, MAX(date) AS until')->get() as $r) {
            $out[(string) $r->platform] = ['since' => substr((string) $r->getAttribute('since'), 0, 10), 'until' => substr((string) $r->getAttribute('until'), 0, 10), 'filling' => false];
        }
        $coverage = [];
        foreach ($out as $platform => $row) {
            $late = $row['until'] === null || $row['until'] < CarbonImmutable::parse($last)->subDay()->toDateString();
            $short = $row['since'] === null || $row['since'] > $from;
            $coverage[$platform] = ['platform' => $platform, 'since' => $short ? $row['since'] : null, 'until' => $late ? $row['until'] : null,
                'filling' => $row['filling'], 'complete' => ! $late && ! $short];
        }

        return $coverage;
    }

    /**
     * Lo que hay que decir en la pantalla: solo las redes con el periodo sin cubrir.
     *
     * @param  array<string, array{platform: string, since: string|null, until: string|null, filling: bool, complete: bool}>  $coverage
     * @return list<array{platform: string, since: string|null, until: string|null, filling: bool}>
     */
    public static function notes(array $coverage): array
    {
        $notes = [];
        foreach ($coverage as $row) {
            if (! $row['complete']) {
                $notes[] = ['platform' => $row['platform'], 'since' => $row['since'], 'until' => $row['until'], 'filling' => $row['filling']];
            }
        }

        return $notes;
    }

    private function currency(Workspace $workspace): string
    {
        return strtoupper((string) ($workspace->currency ?: 'COP'));
    }
}
