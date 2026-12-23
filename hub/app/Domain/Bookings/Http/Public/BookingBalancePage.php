<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Balance\ChargeBalance;
use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Lo que falta de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §3), en su misma página
 * (`BookingManageController`): cuánto queda, el botón para pagarlo y la vuelta de la pasarela, que se consulta aunque el aviso
 * no haya llegado. Corre con el espacio de trabajo activo. Una cita sin anticipo no pasa por aquí: `data` y `state` dan null.
 */
final class BookingBalancePage
{
    /** Pedidos del enlace por cita en un minuto: tocar otra vez devuelve el mismo, pero crear uno llama a la pasarela. */
    private const PER_MINUTE = 6;

    public function __construct(private readonly BalanceBook $book, private readonly ChargeBalance $charge, private readonly CheckPaymentLink $check) {}

    /**
     * ¿Vuelve de pagar lo que falta? La pasarela agrega el pago a la dirección (`BookingHoldPage::isBack`): si es el del
     * anticipo, no. Con el pago ya adentro, deja la cita al día antes de mostrarla (el aviso va en la cola).
     *
     * @return array{paid: string, extra: bool}|bool false: no viene de eso; true: viene y el pago no aparece todavía; si ya
     *                                               entró, cuánto fue y si sobraba (no debía nada: el equipo lo devuelve)
     */
    public function back(Request $request, Workspace $ws, Appointment $a): array|bool
    {
        if (! $a->hasDeposit() || ! BookingHoldPage::isBack($request)) {
            return false;
        }
        $last = self::last($a);
        $payment = $request->query('payment_id') ?? $request->query('id');
        if ($last === null || $payment === BalanceBook::deposit($a)?->provider_payment_id) {
            return false;
        }
        if ($last->status !== 'paid') {
            return true;
        }
        $this->book->update($ws, $a);
        $last->refresh();

        return ['paid' => BookingPageParts::money((string) ($last->received_amount ?? $last->paid_amount), $last->currency), 'extra' => $last->counts_in === null];
    }

    /**
     * Lo que muestra la página. Null: no hubo anticipo o ya no debe nada.
     *
     * @return array{due: string, state: 'due'|'processing'|'closed'}|null `closed`: ya no se puede pagar desde aquí
     */
    public static function data(Appointment $a): ?array
    {
        $state = self::state($a);

        return $state === null || $state === 'paid' ? null : ['due' => BookingPageParts::money((string) $a->balance_due, (string) $a->currency), 'state' => $state];
    }

    /** @return 'due'|'processing'|'closed'|'paid'|null null: no hubo anticipo o no hay nada que cobrarle */
    private static function state(Appointment $a): ?string
    {
        return match (true) {
            ! BalanceBook::chargeable($a) => null,
            (float) $a->balance_due <= 0 => 'paid',
            BalanceBook::live($a)?->processing_at !== null => 'processing',
            default => BalanceBook::payable($a) ? 'due' : 'closed',
        };
    }

    /**
     * Lo que se agrega a `/estado` de una cita con anticipo. Si la persona ya volvió de la pasarela y el pago no aparece, se le
     * pregunta a la pasarela (cada 20 segundos como mucho), igual que con la hora apartada.
     *
     * @return array{balance?: 'due'|'processing'|'closed'|'paid'|null}
     */
    public function status(Request $request, Workspace $ws, Appointment $a): array
    {
        if (! $a->hasDeposit()) {
            return [];
        }
        $last = $request->query('volvio') === '1' ? self::last($a) : null;
        if ($last !== null && in_array($last->status, ['pending', 'expired'], true) && Cache::add('igr-balance-check:'.$ws->id.':'.$last->id, 1, 20)) {
            try {
                $this->check->handle($last);
            } catch (PaymentGatewayException) {
                // La pasarela no responde: queda la tarea que revisa los enlaces.
            }
            $last->refresh();
        }
        if ($last?->status === 'paid') {
            $this->book->update($ws, $a);
        }

        return ['balance' => self::state($a)];
    }

    /**
     * El enlace para pagar lo que falta, o por qué no se puede. Tocarlo otra vez lleva al mismo.
     *
     * @return array{url: string}|array{error: string, status: int}
     */
    public function pay(Workspace $ws, Appointment $a): array
    {
        $key = 'igr-booking:balance:'.$ws->id.':'.$a->id;
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            return ['error' => __('Lo intentaste varias veces seguidas. Espera un minuto y vuelve a tocar «Pagar lo que falta».'), 'status' => 429];
        }
        RateLimiter::hit($key, 60);
        try {
            if ((float) $a->balance_due > 0 && BalanceBook::chargeable($a) && ! BalanceBook::payable($a)) {
                return ['error' => __('Ya pasó el tiempo para pagarlo desde aquí. Escríbele al negocio.'), 'status' => 409];
            }

            return ['url' => (string) $this->charge->handle($ws, $a)->url];
        } catch (BalanceNotPayable $e) {
            return ['error' => $e->reason === 'processing' ? __('Ya hay un pago en proceso. No pagues otra vez: apenas se apruebe te confirmamos.') : __('Esta cita no tiene nada por pagar.'), 'status' => 409];
        } catch (BookingBusy) {
            return ['error' => __('Estamos guardando otro cambio de tu cita. Inténtalo de nuevo en un momento.'), 'status' => 409];
        } catch (PaymentLinkFailed) {
            return ['error' => __('No pudimos abrir el pago. Inténtalo de nuevo en unos minutos o escríbenos.'), 'status' => 503];
        }
    }

    /** El último enlace de lo que falta, pagado o no: el que acaba de abrir quien vuelve. */
    private static function last(Appointment $a): ?PaymentLink
    {
        return PaymentLink::query()->where('balance_for', $a->id)->where('provider', '!=', PaymentLink::MANUAL)->orderByDesc('id')->first();
    }
}
