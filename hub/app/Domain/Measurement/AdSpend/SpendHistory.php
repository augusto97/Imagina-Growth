<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdSpend;

use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\BackfillAdSpend;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Models\AdSpendDaily;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Los días de gasto de una cuenta de anuncios (0.75.0): trae rangos por partes y anota en el destino los que ya hay sin
 * huecos (`spend_from` a `spend_through`), que es lo que miran los tableros para saber si pueden calcular el retorno.
 */
final class SpendHistory
{
    /** Lo que se trae al conectar. */
    public const DAYS = 90;

    /** Días por petición: Meta pide rangos cortos con el detalle por anuncio y TikTok acepta hasta 30. */
    public const CHUNK = 10;

    /** Una cuenta que ya tenía gasto de más atrás lo completa hasta trece meses. */
    private const MAX_DAYS = 395;

    public function __construct(private readonly ImportAdSpend $import) {}

    /** Encola lo que falta de la historia si la cuenta es nueva o cambió; con `$again`, también si quedó a medias. */
    public function start(AdDestination $destination, bool $again = false): bool
    {
        if (! $destination->isActive() || ! $this->import->supports($destination)) {
            return false;
        }
        $this->checkAccount($destination);
        if ($destination->spend_filled_at !== null || ($destination->spend_tried_at !== null && ! $again)) {
            return false;
        }
        $destination->forceFill(['spend_tried_at' => now()])->save();
        BackfillAdSpend::dispatch($destination->workspace_id, $destination->id)->afterCommit();

        return true;
    }

    /**
     * Trae de `$from` a `$to` en orden y por partes; cada parte que llega queda anotada aunque la siguiente falle.
     *
     * @throws Throwable el error de la plataforma, ya guardado en el destino
     */
    public function import(AdDestination $destination, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $this->checkAccount($destination);
        $rows = 0;
        try {
            for ($start = $from; $start->lessThanOrEqualTo($to); $start = $start->addDays(self::CHUNK)) {
                $end = $start->addDays(self::CHUNK - 1)->min($to);
                $rows += $this->import->handle($destination, $start, $end);
                $this->cover($destination, $start, $end);
            }
        } catch (Throwable $e) {
            $message = mb_substr(Pii::scrub($e->getMessage()), 0, 500);
            // El error de un envío manda en el resumen: el del gasto se ve en su propia línea (0.77.0).
            $destination->forceFill(['spend_error' => $message, 'last_error' => $destination->fresh()?->deliveryError() ?? $message])->save();

            throw $e;
        }

        return $rows;
    }

    /** El primer día de la importación diaria: si hubo días que fallaron, desde el último completo. */
    public static function resumeFrom(AdDestination $destination, CarbonImmutable $from, CarbonImmutable $yesterday): CarbonImmutable
    {
        $through = $destination->spend_through;

        return $through === null || $through->greaterThanOrEqualTo($from) ? $from : $through->max($yesterday->subDays(self::DAYS - 1));
    }

    /** Hasta qué día se trae la historia: 90 días, o lo más viejo que ya había de esa red. */
    public static function target(AdDestination $destination, CarbonImmutable $yesterday): CarbonImmutable
    {
        $target = $yesterday->subDays(self::DAYS - 1);
        $oldest = AdSpendDaily::query()->where('workspace_id', $destination->workspace_id)->where('platform', $destination->platform->value)->min('date');

        return $oldest === null ? $target : CarbonImmutable::parse((string) $oldest)->startOfDay()->min($target)->max($yesterday->subDays(self::MAX_DAYS));
    }

    /** Suma un rango importado a los días sin huecos; si queda separado de los que había, manda el más nuevo. */
    private function cover(AdDestination $destination, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $since = $destination->spend_from;
        $until = $destination->spend_through;
        if ($since !== null && $until !== null) {
            if ($from->lessThanOrEqualTo($until->addDay()) && $to->greaterThanOrEqualTo($since->subDay())) {
                $from = $from->min($since);
                $to = $to->max($until);
            } elseif ($to->lessThan($since)) {
                return;
            }
        }
        $old = $destination->spend_error;
        $destination->forceFill(['spend_from' => $from->toDateString(), 'spend_through' => $to->toDateString(), 'spend_error' => null]
            // El aviso rojo del destino era de este gasto: ya se arregló (queda el de un envío, si lo hay).
            + ($old !== null && $destination->last_error === $old ? ['last_error' => $destination->fresh()?->deliveryError()] : []))->save();
    }

    /** Otra cuenta de anuncios en el mismo destino: su historia se trae de nuevo. */
    private function checkAccount(AdDestination $destination): void
    {
        $id = $destination->credential(match ($destination->platform) {
            Platform::Google => 'ads_customer_id',
            Platform::TikTok => 'advertiser_id',
            default => 'ad_account_id',
        });
        $account = mb_substr((string) preg_replace('/\D/', '', (string) $id), 0, 64);
        if ($destination->spend_account !== $account) {
            $destination->forceFill(['spend_account' => $account, 'spend_from' => null, 'spend_through' => null, 'spend_tried_at' => null, 'spend_filled_at' => null, 'spend_error' => null])->save();
        }
    }
}
