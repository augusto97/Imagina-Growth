<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Predictions\Support;

use App\Domain\Intelligence\Predictions\Models\PredictionRun;
use Carbon\CarbonImmutable;

/**
 * Cuándo corren las predicciones y cuándo estará lista cada una (0.33.0, revisión de módulos R12). Es **la** hora del
 * programador (`PredictionsServiceProvider`) y lo que dice la pantalla de Predicciones en lugar de «Datos insuficientes»
 * sin más: se calculan al terminar la importación, cada noche y, el valor futuro, cada domingo con el servicio `hub/ml`.
 */
final class PredictionSchedule
{
    /** Cada noche, después de igr:nightly (RFM a las 02:30), en la zona del programador. */
    public const NIGHTLY_AT = '03:40';

    /** El reentrenamiento con el servicio de predicciones: los domingos. */
    public const TRAINING_DAY = 0;

    public const TRAINING_AT = '04:20';

    /**
     * Horas después de terminar la importación en que una predicción todavía sin calcular se da por «en camino»:
     * `ProcessImportedHistory` corre 2 minutos después y espera a la ingesta hasta unos 12; más que eso es una falla.
     */
    public const AFTER_IMPORT_HOURS = 2;

    /** Los modelos que solo se calculan al reentrenar (con el servicio de predicciones). */
    public const TRAINED = ['clv'];

    public static function nextNightly(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now = self::now($now);
        [$h, $m] = self::hm(self::NIGHTLY_AT);
        $at = $now->setTime($h, $m);

        return ($at->lessThanOrEqualTo($now) ? $at->addDay() : $at)->utc();
    }

    public static function nextTraining(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now = self::now($now);
        [$h, $m] = self::hm(self::TRAINING_AT);
        $at = $now->setTime($h, $m)->addDays((self::TRAINING_DAY - $now->dayOfWeek + 7) % 7);

        return ($at->lessThanOrEqualTo($now) ? $at->addWeek() : $at)->utc();
    }

    /**
     * Cuándo estará lista una predicción, o null si ya lo está (`completed` o `heuristic`):
     *   - `after_import`: la historia de la tienda se está importando; se calcula al terminar;
     *   - `soon`: la importación terminó hace poco y se está calculando;
     *   - `more_data`: le faltan datos (`need`/`have` clientes y, el valor futuro, `need_months`/`have_months`); se
     *     revisa cada noche;
     *   - `service`: el valor futuro necesita el servicio de predicciones, que no está configurado;
     *   - `at`: la próxima corrida (`at`, ISO 8601), la nocturna o, el valor futuro, la del domingo.
     *
     * @param  array{importing: bool, imported_at: ?CarbonImmutable}  $import
     * @return array{when: string, at?: string, need?: int, have?: int, need_months?: int, have_months?: int}|null
     */
    public static function readiness(string $model, ?PredictionRun $run, bool $mlConfigured, array $import, ?CarbonImmutable $now = null): ?array
    {
        $now = self::now($now);
        if ($run !== null && in_array($run->status, ['completed', 'heuristic'], true)) {
            return null;
        }
        if ($import['importing']) {
            return ['when' => 'after_import'];
        }
        $imported = $import['imported_at'];
        if ($imported !== null && $imported->greaterThan($now->subHours(self::AFTER_IMPORT_HOURS))
            && ($run === null || $run->trained_at->lessThan($imported))) {
            return ['when' => 'soon'];
        }
        $trained = in_array($model, self::TRAINED, true);
        if ($run !== null && $run->status === 'insufficient_data') {
            return ['when' => 'more_data', ...self::missing($model, (array) $run->metrics)];
        }
        if ($trained && ! $mlConfigured) {
            return ['when' => 'service'];
        }

        return ['when' => 'at', 'at' => ($trained ? self::nextTraining($now) : self::nextNightly($now))->toIso8601String()];
    }

    /**
     * Cuántos clientes (y meses de historia) le faltan, con los umbrales de `igr-predictions.thresholds`.
     *
     * @param  array<string, mixed>  $metrics
     * @return array{need?: int, have?: int, need_months?: int, have_months?: int}
     */
    private static function missing(string $model, array $metrics): array
    {
        $t = (array) config('igr-predictions.thresholds');
        if (isset($metrics['repeat_customers'])) {
            $need = (int) ($model === 'churn' ? ($t['heuristic_repeat_customers'] ?? 50) : ($t['edno_repeat_customers'] ?? 300));

            return ['need' => $need, 'have' => (int) $metrics['repeat_customers']];
        }
        if ($model === 'clv' && isset($metrics['customers'], $metrics['history_months'])) {
            return [
                'need' => (int) ($t['clv_customers'] ?? 500), 'have' => (int) $metrics['customers'],
                'need_months' => (int) ($t['clv_history_months'] ?? 12), 'have_months' => (int) $metrics['history_months'],
            ];
        }

        return [];
    }

    private static function now(?CarbonImmutable $now): CarbonImmutable
    {
        $tz = (string) (config('app.schedule_timezone') ?: config('app.timezone', 'UTC'));

        return ($now ?? CarbonImmutable::now())->setTimezone($tz);
    }

    /** @return array{int, int} */
    private static function hm(string $time): array
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return [$h, $m];
    }
}
