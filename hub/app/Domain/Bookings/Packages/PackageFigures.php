<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;

/**
 * Las cifras de un paquete comprado (0.83.0, docs/diseno/paquetes-sesiones.md §6.1), sacadas del libro: **las únicas**. Ninguna pantalla,
 * mensaje ni el agente suma o resta.
 *
 * - `total`: las que compró más las que el equipo le regaló. `used`: las que gastó, con las que ya había usado antes de registrarlo
 *   y las que el equipo le quitó. `available`: las que puede usar. `lost`: las que se perdieron al vencer o al devolverlo.
 *   Siempre `total = used + available + lost`.
 *
 * @phpstan-type Figures array{total: int, used: int, available: int, lost: int}
 */
final class PackageFigures
{
    /** @return Figures */
    public static function of(PackagePurchase $p): array
    {
        return self::for([$p])[$p->id];
    }

    /**
     * De varias compras, en una consulta.
     *
     * @param  iterable<PackagePurchase>  $purchases
     * @return array<string, Figures> por ULID de la compra
     */
    public static function for(iterable $purchases): array
    {
        $byId = [];
        foreach ($purchases as $p) {
            $byId[$p->id] = $p;
        }
        $sums = [];
        foreach ($byId === [] ? [] : PackageMovement::query()->whereIn('purchase_id', array_keys($byId))->groupBy('purchase_id', 'kind')
            ->selectRaw('purchase_id, kind, SUM(amount) AS n')->toBase()->get() as $row) {
            $sums[(string) $row->purchase_id][(string) $row->kind] = (int) $row->n;
        }
        $out = [];
        foreach ($byId as $id => $p) {
            $s = $sums[$id] ?? [];
            $total = $p->sessions + max(0, $s['adjust'] ?? 0);
            $lost = max(0, -($s['expire'] ?? 0)) + max(0, -($s['refund'] ?? 0));
            $available = $p->status === 'active' ? $p->remaining : 0;
            $out[$id] = ['total' => $total, 'available' => $available, 'lost' => $lost, 'used' => $p->paid_at === null ? 0 : max(0, $total - $available - $lost)];
        }

        return $out;
    }

    /**
     * Qué número es una cita dentro de su paquete, por la fecha de las citas («es la 4 de 10»); null si no gasta una sesión.
     *
     * @return array{number: int, total: int}|null
     */
    public static function position(Appointment $a): ?array
    {
        $p = $a->payment_status === 'package' ? PackageReturn::purchase($a) : null;
        if ($p === null) {
            return null;
        }
        $spent = PackageMovement::query()->select('appointment_id')->where('purchase_id', $p->id)->where('kind', 'use')
            ->whereNotIn('appointment_id', PackageMovement::query()->select('appointment_id')->where('purchase_id', $p->id)->where('kind', 'return')->whereNotNull('appointment_id'));
        $order = array_values(Appointment::query()->whereIn('id', $spent)->orderBy('starts_at')->orderBy('id')->pluck('id')->all());
        $at = array_search($a->id, $order, true);
        if ($at === false) {
            return null;
        }
        $f = self::of($p);

        // Las que gastó sin una cita (antes de registrar el paquete o quitadas por el equipo) van primero.
        return ['number' => max(0, $f['used'] - count($order)) + $at + 1, 'total' => $f['total']];
    }
}
