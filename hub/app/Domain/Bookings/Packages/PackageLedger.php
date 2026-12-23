<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Exceptions\PackageEmpty;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * El libro de sesiones de los paquetes comprados (0.83.0, docs/diseno/paquetes-sesiones.md §6.1). **Lo único** que escribe
 * `package_movements` y, de una compra, `remaining`, `status`, `expires_at` y `expiring_mark`: siempre con la fila de la compra
 * bloqueada, y `remaining` es la suma del libro, nunca una resta a ciegas.
 *
 * - Nunca queda negativo: la última sesión la usa uno solo (`PackageEmpty` para el otro).
 * - Una cita descuenta y devuelve una sola vez (índice único): repetir cualquier paso no cambia nada.
 * - Una compra devuelta (`refunded`) no se vuelve a mover.
 *
 * Quien lo llama decide si corresponde (`BookingRules`, `PackageReturn`, el equipo) y guarda la auditoría. Corre con el espacio de
 * trabajo activo. El orden de los candados: la agenda, la cita, la compra.
 */
final class PackageLedger
{
    /** Los días que se puede usar una sesión que devolvió el negocio cuando el paquete ya había vencido. */
    public const GRACE_DAYS = 30;

    /** Cuántas sesiones puede tener disponibles, sumando las que regala el equipo. */
    public const MAX = 999;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * Pagó: la compra queda activa con sus sesiones, y vence contando desde el día en que pagó.
     *
     * @param  int  $alreadyUsed  las que ya había usado antes de registrarla
     * @param  CarbonInterface|null  $expiresAt  otro vencimiento (una compra de antes); null: el del paquete
     * @return bool si la activó ahora (false: ya estaba)
     */
    public function open(PackagePurchase $purchase, CarbonInterface $paidAt, int $alreadyUsed = 0, ?CarbonInterface $expiresAt = null, ?string $userId = null): bool
    {
        return $this->locked($purchase, function (PackagePurchase $p) use ($paidAt, $alreadyUsed, $expiresAt, $userId): bool {
            if ($p->status !== 'pending') {
                return false;
            }
            $p->paid_at = CarbonImmutable::instance($paidAt)->utc();
            $p->expires_at = $expiresAt ?? ($p->valid_days !== null ? self::endOfDay($this->current->get(), $paidAt, $p->valid_days) : null);
            $this->write($p, 'purchase', $p->sessions, userId: $userId);
            if ($alreadyUsed > 0) {
                $this->write($p, 'adjust', -$alreadyUsed, userId: $userId, reason: __('Las que ya había usado antes de registrar el paquete.'));
            }
            $this->settle($p);

            return true;
        }) === true;
    }

    /**
     * Una cita usa una sesión. Va dentro de la transacción que crea la cita: si la cita no queda, la sesión tampoco se gasta.
     *
     * @throws PackageEmpty ya no quedan, venció o se devolvió
     */
    public function use(PackagePurchase $purchase, Appointment $appointment, ?string $userId = null): void
    {
        $this->locked($purchase, function (PackagePurchase $p) use ($appointment, $userId): bool {
            if ($this->moved($appointment, 'use')) {
                return false;
            }
            if ($p->status !== 'active' || $p->remaining < 1 || $p->isExpired()) {
                throw new PackageEmpty;
            }
            $movement = $this->write($p, 'use', -1, $appointment->id, $userId);
            $this->settle($p);
            PackageEvents::used($this->current->get(), $p, $appointment, $movement);

            return true;
        }, new PackageEmpty);
    }

    /**
     * La sesión de una cita vuelve. Si la devuelve el negocio (`$byBusiness`) y el paquete ya venció, esa sesión se puede usar
     * `GRACE_DAYS` días más; las que se perdieron al vencer no vuelven.
     *
     * @return bool si la devolvió ahora (false: ya había vuelto, la cita no usó ninguna, el paquete se devolvió o ya venció)
     */
    public function giveBack(Appointment $appointment, bool $byBusiness, ?string $userId = null, ?string $reason = null): bool
    {
        $purchase = $appointment->package_purchase_id !== null ? PackagePurchase::query()->find($appointment->package_purchase_id) : null;

        return $purchase !== null && $this->locked($purchase, function (PackagePurchase $p) use ($appointment, $byBusiness, $userId, $reason): bool {
            if (! in_array($p->status, ['active', 'used', 'expired'], true) || ! $this->moved($appointment, 'use') || $this->moved($appointment, 'return')) {
                return false;
            }
            $this->lapse($p); // si venció y la tarea de cada hora no ha pasado, lo que quedaba se pierde primero
            if ($p->isExpired() && ! $byBusiness) {
                return false;
            }
            $this->write($p, 'return', 1, $appointment->id, $userId, $reason);
            if ($p->isExpired()) {
                $p->expires_at = self::endOfDay($this->current->get(), CarbonImmutable::now(), self::GRACE_DAYS);
            }
            $this->settle($p);

            return true;
        }) === true;
    }

    /**
     * El equipo suma o quita sesiones.
     *
     * @param  int|null  $expected  las disponibles que veía quien lo hace: si cambiaron, no se aplica (dos toques, dos personas)
     *
     * @throws InvalidArgumentException el mensaje dice por qué no
     */
    public function adjust(PackagePurchase $purchase, int $amount, string $reason, string $userId, ?int $expected = null): void
    {
        $this->locked($purchase, function (PackagePurchase $p) use ($amount, $reason, $userId, $expected): bool {
            self::editable($p);
            $this->lapse($p);
            if ($p->isExpired()) {
                throw new InvalidArgumentException(__('Este paquete ya venció. Cambia primero su vencimiento.'));
            }
            if ($expected !== null && $expected !== $p->remaining) {
                throw new InvalidArgumentException(__('Las sesiones cambiaron mientras tanto. Revisa cuántas quedan e inténtalo de nuevo.'));
            }
            if ($amount === 0 || $p->remaining + $amount > self::MAX) {
                throw new InvalidArgumentException(__('Escribe cuántas sesiones quieres sumar o quitar.'));
            }
            if ($p->remaining + $amount < 0) {
                throw new InvalidArgumentException(trans_choice('{0} No le quedan sesiones para quitar.|{1} Solo le queda :count sesión.|[2,*] Solo le quedan :count sesiones.', $p->remaining, ['count' => $p->remaining]));
            }
            $this->write($p, 'adjust', $amount, userId: $userId, reason: $reason);
            $this->settle($p);

            return true;
        });
    }

    /**
     * Otro vencimiento (el final de ese día) o ninguno. Si el paquete ya había vencido, vuelven las sesiones que se perdieron.
     *
     * @throws InvalidArgumentException el mensaje dice por qué no
     */
    public function moveExpiry(PackagePurchase $purchase, ?CarbonInterface $until, string $reason, string $userId): void
    {
        $this->locked($purchase, function (PackagePurchase $p) use ($until, $reason, $userId): bool {
            self::editable($p);
            if ($until !== null && ! $until->isFuture()) {
                throw new InvalidArgumentException(__('Elige una fecha de hoy en adelante.'));
            }
            $this->lapse($p);
            $lost = $p->status === 'expired' ? -$this->sum($p, 'expire') : 0;
            if ($lost > 0) {
                $this->write($p, 'expire', $lost, userId: $userId, reason: $reason);
            }
            $p->expires_at = $until !== null ? CarbonImmutable::instance($until)->utc() : null;
            $this->settle($p);

            return true;
        });
    }

    /** Venció: lo que quedaba se pierde. @return bool si venció ahora */
    public function expire(PackagePurchase $purchase): bool
    {
        return $this->locked($purchase, fn (PackagePurchase $p): bool => $this->lapse($p)) === true;
    }

    /**
     * Se devolvió el paquete: las disponibles quedan en 0 y no se vuelve a mover. Las citas que ya agendó no se cancelan.
     *
     * @param  string|null  $amount  cuánto dinero se devolvió, para la historia
     * @return bool si lo hizo ahora
     */
    public function refund(PackagePurchase $purchase, ?string $amount, ?string $userId = null, ?string $reason = null): bool
    {
        return $this->locked($purchase, function (PackagePurchase $p) use ($amount, $userId, $reason): bool {
            if ($p->status === 'refunded') {
                return false;
            }
            if ($p->remaining > 0) {
                $this->write($p, 'refund', -$p->remaining, userId: $userId, reason: $reason);
            }
            $p->status = 'refunded';
            $p->refunded_amount = $amount;
            $p->refunded_at = CarbonImmutable::now();
            $p->save();

            return true;
        }) === true;
    }

    /** Ya salió el aviso de que vence en esos días. @return bool si no había salido */
    public function announced(PackagePurchase $purchase, int $mark): bool
    {
        return $this->locked($purchase, function (PackagePurchase $p) use ($mark): bool {
            if ($p->status !== 'active' || $p->expires_at === null || PackageExpiry::mark($p->expires_at) !== $mark || $p->expiring_mark === $mark) {
                return false;
            }
            $p->expiring_mark = $mark;

            return $p->save();
        }) === true;
    }

    /** El final del día que cae `$days` días después, en la zona del negocio: «vence el 21 de marzo» incluye todo el 21. */
    public static function endOfDay(Workspace $ws, CarbonInterface $from, int $days = 0): CarbonImmutable
    {
        return CarbonImmutable::instance($from)->setTimezone($ws->timezone ?: 'America/Bogota')->addDays($days)->endOfDay()->startOfSecond()->utc();
    }

    /**
     * Trabaja con la fila de la compra bloqueada y deja la del que llama al día.
     *
     * @template T
     *
     * @param  Closure(PackagePurchase): T  $work
     * @return T|null null si la compra ya no existe
     */
    private function locked(PackagePurchase $purchase, Closure $work, ?PackageEmpty $missing = null): mixed
    {
        $result = DB::transaction(function () use ($purchase, $work, $missing): mixed {
            $row = PackagePurchase::query()->lockForUpdate()->find($purchase->id);
            if ($row === null) {
                return $missing !== null ? throw $missing : null;
            }
            $done = $work($row);
            $purchase->setRawAttributes($row->getAttributes(), true);
            // Los grupos de clientes que miran paquetes se recalculan también con lo que no es un evento (ajustar, devolver, otra fecha).
            if ($done === true) {
                DB::afterCommit(fn () => rescue(fn () => SegmentSignals::packageChanged($row->workspace_id, $row->contact_id)));
            }

            return $done;
        }, 3);

        return $result;
    }

    private function write(PackagePurchase $p, string $kind, int $amount, ?string $appointmentId = null, ?string $userId = null, ?string $reason = null): PackageMovement
    {
        $movement = PackageMovement::query()->create(['workspace_id' => $p->workspace_id, 'purchase_id' => $p->id, 'kind' => $kind, 'amount' => $amount,
            'appointment_id' => $appointmentId, 'user_id' => $userId, 'reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null]);
        $left = $this->sum($p);
        if ($left < 0) {
            throw new LogicException('package_balance_below_zero');
        }
        $p->remaining = $left;

        return $movement;
    }

    /** La suma del libro, con lo último que se guardó (una lectura bloqueante: la de la transacción podría ser de antes). */
    private function sum(PackagePurchase $p, ?string $kind = null): int
    {
        return (int) PackageMovement::query()->where('purchase_id', $p->id)->when($kind !== null, fn ($q) => $q->where('kind', $kind))->lockForUpdate()->sum('amount');
    }

    private function moved(Appointment $appointment, string $kind): bool
    {
        return PackageMovement::query()->where('appointment_id', $appointment->id)->where('kind', $kind)->lockForUpdate()->exists();
    }

    /** Si ya venció, se pierde lo que quedaba. */
    private function lapse(PackagePurchase $p): bool
    {
        if ($p->status !== 'active' || ! $p->isExpired()) {
            return false;
        }
        $lost = $p->remaining;
        if ($lost > 0) {
            $this->write($p, 'expire', -$lost);
        }
        $p->status = 'expired';
        $p->save();
        PackageEvents::expired($this->current->get(), $p, $lost);

        return true;
    }

    /** El estado que corresponde a lo que quedó. Los avisos de «por vencer» cuentan desde aquí. */
    private function settle(PackagePurchase $p): void
    {
        $before = $p->status;
        $p->status = $p->remaining > 0 ? 'active' : ($before === 'expired' && $p->isExpired() ? 'expired' : 'used');
        if ($p->isDirty('expires_at')) {
            $p->expiring_mark = $p->expires_at !== null ? PackageExpiry::mark($p->expires_at) : null;
        }
        $p->save();
        if ($before === 'active' && $p->status === 'used') {
            PackageEvents::finished($this->current->get(), $p);
        }
    }

    private static function editable(PackagePurchase $p): void
    {
        if ($p->status === 'pending') {
            throw new InvalidArgumentException(__('Todavía no lo ha pagado.'));
        }
        if ($p->status === 'refunded') {
            throw new InvalidArgumentException(__('Este paquete ya se devolvió.'));
        }
    }
}
