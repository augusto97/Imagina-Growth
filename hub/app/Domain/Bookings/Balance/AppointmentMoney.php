<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * El dinero de una cita para otros sistemas (0.82.0, docs/api-publica.md §7): lo que vale, lo que ha pagado (sin lo devuelto) y lo
 * que falta. Si la agenda no le cobra (`payment_status` null, o `package`: gastó una sesión de su paquete, 0.83.0), lo pagado y lo que
 * falta van en null.
 */
final class AppointmentMoney
{
    /** @return array{total: string|null, paid: string|null, balance_due: string|null, currency: string|null} */
    public static function of(Appointment $a): array
    {
        $value = $a->total ?? $a->price;
        $charged = self::charged($a);

        return [
            'total' => $value !== null ? Decimal::of($value) : null,
            'paid' => $charged ? RefundPolicy::pending($a) : null,
            'balance_due' => $charged ? Decimal::of($a->balance_due) : null,
            'currency' => $value !== null ? $a->currency : null,
        ];
    }

    /**
     * Lo que suman los webhooks `appointment.*`, solo si la agenda le cobró. `paid` ya es si pagó al reservar: lo que ha pagado va en
     * `paid_amount`, como en los de los cobros.
     *
     * @return array<string, string|null>
     */
    public static function webhook(string $workspaceId, ?string $appointmentId): array
    {
        $ws = $appointmentId === null ? null : Workspace::query()->find($workspaceId);
        $money = $ws === null ? null : app(CurrentWorkspace::class)->run($ws, function () use ($appointmentId): ?array {
            $a = Appointment::query()->find($appointmentId);

            return $a === null || ! self::charged($a) ? null : self::of($a);
        });

        return $money === null ? [] : ['total' => $money['total'], 'paid_amount' => $money['paid'], 'balance_due' => $money['balance_due'], 'currency' => $money['currency']];
    }

    private static function charged(Appointment $a): bool
    {
        return $a->payment_status !== null && $a->payment_status !== 'package';
    }
}
