<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use Carbon\CarbonImmutable;

/**
 * Si la sesión vuelve al cancelar una cita de un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §4): cuando cancela el cliente, con la
 * anticipación que dice **su compra** (no la del paquete de hoy); cuando cancela el negocio, siempre. La página y el chat lo dicen
 * **antes** de cancelar (`before`) y después (`after`) con esta misma regla.
 */
final class PackageReturn
{
    public static function purchase(Appointment $a): ?PackagePurchase
    {
        return $a->package_purchase_id !== null ? PackagePurchase::query()->find($a->package_purchase_id) : null;
    }

    /**
     * Hasta cuándo se puede mover una cita de un paquete: hasta que vence o, si el equipo la dejó después, hasta su hora de ahora.
     * Null: sin límite, o no es de un paquete.
     */
    public static function movableUntil(Appointment $a): ?CarbonImmutable
    {
        return ($a->payment_status === 'package' ? self::purchase($a) : null)?->bookableUntil()?->max(CarbonImmutable::instance($a->starts_at));
    }

    /** ¿La sesión de esa cita ya volvió? */
    public static function returned(Appointment $a): bool
    {
        return PackageMovement::query()->where('appointment_id', $a->id)->where('kind', 'return')->exists();
    }

    /** ¿Recupera la sesión si el cliente cancela ahora? */
    public static function onCancel(Appointment $a, ?PackagePurchase $p): bool
    {
        return $p !== null && in_array($p->status, ['active', 'used'], true) && ! $p->isExpired() && $p->return_hours !== null
            && CarbonImmutable::instance($a->starts_at)->subHours($p->return_hours)->greaterThanOrEqualTo(CarbonImmutable::now());
    }

    /** Lo que se le dice antes de cancelar; null si la cita no es de un paquete. */
    public static function before(Appointment $a): ?string
    {
        if ($a->payment_status !== 'package') {
            return null;
        }
        $p = self::purchase($a);

        return match (true) {
            self::onCancel($a, $p) => (string) __('Si la cancelas ahora, recuperas la sesión de tu paquete.'),
            $p !== null && $p->return_hours !== null && in_array($p->status, ['active', 'used'], true) && ! $p->isExpired() => trans_choice('{1} Falta menos de :count hora: si la cancelas, no recuperas la sesión de tu paquete.|[2,*] Faltan menos de :count horas: si la cancelas, no recuperas la sesión de tu paquete.', max(1, $p->return_hours), ['count' => $p->return_hours]),
            default => (string) __('Si la cancelas, no recuperas la sesión de tu paquete.'),
        };
    }

    /** Lo que se le dice de una que ya se canceló; null si no es de un paquete. */
    public static function after(Appointment $a): ?string
    {
        if ($a->payment_status !== 'package') {
            return null;
        }
        $p = self::purchase($a);

        return self::returned($a) && $p !== null ? __('Recuperaste la sesión.').' '.PackageTexts::left($p) : (string) __('No recuperas la sesión de tu paquete.');
    }
}
