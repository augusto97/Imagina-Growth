<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Lo que se le dice al cliente de sus paquetes (0.83.0, docs/diseno/paquetes-sesiones.md §4): la página, el chat, los correos y el
 * agente usan estas mismas frases, con las cifras ya calculadas (`PackageFigures`).
 */
final class PackageTexts
{
    /**
     * «Te quedan 6 de 10.»
     *
     * @param  array{total: int, used: int, available: int, lost: int}|null  $f  sus cifras, si ya se tienen
     */
    public static function left(PackagePurchase $p, ?array $f = null): string
    {
        $f ??= PackageFigures::of($p);

        if ($f['lost'] > 0 && $f['available'] === 0) {
            return (string) __('Usaste :count de :total.', ['count' => $f['used'], 'total' => $f['total']]);
        }

        return trans_choice('{0} Ya usaste las :total sesiones.|{1} Te queda :count de :total.|[2,*] Te quedan :count de :total.', $f['available'], ['count' => $f['available'], 'total' => $f['total']]);
    }

    /** «Es la 4 de 10 de tu paquete.»; null si la cita no usa un paquete. */
    public static function position(Appointment $a): ?string
    {
        $at = PackageFigures::position($a);

        return $at !== null ? (string) __('Es la :n de :total de tu paquete.', ['n' => $at['number'], 'total' => $at['total']]) : null;
    }

    /** «Vence el 21 de marzo.»; null si no vence. */
    public static function expires(Workspace $ws, PackagePurchase $p): ?string
    {
        return $p->expires_at !== null ? (string) __('Vence el :date.', ['date' => self::date($ws, $p->expires_at)]) : null;
    }

    /** «Tu paquete vence el 21 de marzo. Elige una fecha antes.» */
    public static function tooLate(Workspace $ws, PackagePurchase $p): string
    {
        return $p->expires_at !== null ? (string) __('Tu paquete vence el :date. Elige una fecha antes.', ['date' => self::date($ws, $p->expires_at)]) : (string) __('Elige otra fecha.');
    }

    /** «Tu paquete vence el 21 de marzo y no hay horarios libres antes.» */
    public static function noneBefore(Workspace $ws, PackagePurchase $p): string
    {
        return $p->expires_at !== null ? (string) __('Tu paquete vence el :date y no hay horarios libres antes.', ['date' => self::date($ws, $p->expires_at)]) : (string) __('No hay horarios libres.');
    }

    /** «Tu paquete vence el 21 de marzo y no hay más horarios antes.», cuando ya vio algunos. */
    public static function noMoreBefore(Workspace $ws, PackagePurchase $p): string
    {
        return $p->expires_at !== null ? (string) __('Tu paquete vence el :date y no hay más horarios antes.', ['date' => self::date($ws, $p->expires_at)]) : (string) __('No hay más horarios después de esos.');
    }

    /** Hasta cuándo sirve uno que se vende: «Sirve 90 días desde que lo pagas.» */
    public static function valid(?int $days): string
    {
        return $days === null ? (string) __('No vence.') : trans_choice('{1} Sirve :count día desde que lo pagas.|[2,*] Sirve :count días desde que lo pagas.', $days, ['count' => $days]);
    }

    /** Qué pasa con la sesión si cancela, dicho antes de pagar. */
    public static function returns(?int $hours): string
    {
        return match (true) {
            $hours === null => (string) __('Si cancelas una cita, esa sesión no se recupera.'),
            $hours === 0 => (string) __('Si cancelas antes de la cita, recuperas la sesión.'),
            default => trans_choice('{1} Si cancelas con :count hora o más de anticipación, recuperas la sesión.|[2,*] Si cancelas con :count horas o más de anticipación, recuperas la sesión.', $hours, ['count' => $hours]),
        };
    }

    /** «21 de marzo», y con el año si no es el de hoy. */
    public static function date(Workspace $ws, CarbonInterface $at): string
    {
        $tz = $ws->timezone ?: 'America/Bogota';
        $local = PublicBooking::es(CarbonImmutable::instance($at)->setTimezone($tz));

        return $local->isoFormat($local->year === CarbonImmutable::now($tz)->year ? 'D [de] MMMM' : 'D [de] MMMM [de] YYYY');
    }
}
