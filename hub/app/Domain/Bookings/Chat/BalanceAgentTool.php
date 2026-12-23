<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Balance\ChargeBalance;
use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Lo que falta de una cita que se reservó con un anticipo, para el agente (0.82.0, docs/diseno/anticipos-citas.md §3): las cifras
 * van en `my_appointments` (`facts`) y el enlace lo da `pay_appointment_balance`. El modelo no calcula nada: el saldo es el de
 * la cita (`BalanceBook`) y el enlace es el mismo de la página y del equipo (`ChargeBalance`).
 *
 * Sigue el criterio del enlace de una reserva (0.79.0), no el de `send_charge` (0.80.0): no mira si la IA puede mandar cobros,
 * porque lo prendió el negocio al pedir un anticipo en ese servicio y solo sale cuando la persona quiere pagar su propia cita.
 * Crear uno, solo si la IA atiende sola (`AgentRun::$organizing`): en una sugerencia, un seguimiento o la prueba, no.
 */
final class BalanceAgentTool
{
    public const NAME = 'pay_appointment_balance';

    /** Citas ya pasadas que todavía deben algo, o canceladas que había pagado: las más recientes. */
    private const PAST = 3;

    /** Hasta cuántos días después de la última novedad se dice en qué quedó el pago de una cancelada. */
    private const REFUND_DAYS = 60;

    /** En el chat de la web pudo escribir los datos de otra persona. */
    private const WHO = 'Falta una parte por pagar, pero en el chat de la web no sabemos quién escribe: no digas cifras. Dile que lo ve y lo paga en el enlace de su cita, que le llegó al agendar, o pásala a una persona.';

    public function __construct(private readonly ChargeBalance $charge) {}

    /** ¿El negocio pide anticipos o le deben el saldo de alguna cita? Si no, el agente ve lo mismo de siempre. */
    public static function used(): bool
    {
        return BookingService::query()->whereIn('deposit_type', ['percent', 'fixed'])->exists() || Appointment::query()->where('balance_due', '>', 0)->exists();
    }

    /**
     * Lo que ha pagado y lo que falta de esa cita. En el chat de la web, solo si se reservó ahí mismo: pudo escribir los datos
     * de otra persona.
     *
     * @return array<string, mixed>
     */
    public static function facts(AgentRun $run, Appointment $a): array
    {
        if ($a->payment_status !== 'paid') {
            return [];
        }
        if ((float) $a->balance_due <= 0) {
            return ['paid' => true];
        }

        return ! self::known($run, $a) ? ['payment' => 'deposit_paid', 'payment_note' => self::WHO] : [
            'payment' => 'deposit_paid', 'total' => $a->total, 'amount_paid' => RefundPolicy::pending($a), 'due' => $a->balance_due, 'currency' => $a->currency,
            'due_status' => BalanceBook::live($a)?->processing_at !== null ? 'processing' : 'waiting',
        ];
    }

    /**
     * Las que ya pasaron y todavía deben algo (hasta `BalanceBook::PAYABLE_DAYS` días después), con lo que falta.
     *
     * @return array<string, mixed>
     */
    public static function past(AgentRun $run, string $contactId): array
    {
        $past = Appointment::query()->where('contact_id', $contactId)->where('balance_due', '>', 0)->where('starts_at', '<=', now())
            ->orderByDesc('starts_at')->limit(self::PAST)->get()->filter(fn (Appointment $a) => BalanceBook::payable($a) && self::known($run, $a));

        return $past->isEmpty() ? [] : ['past_with_due' => $past->map(fn (Appointment $a) => self::about($run, $a) + self::facts($run, $a))->values()->all()];
    }

    /**
     * Las que se cancelaron hace poco y había pagado (0.85.0): en qué quedó ese dinero, ya escrito (`RefundPolicy::told`). Así «¿y mi
     * devolución?» se responde con un hecho, también si le devolvieron solo una parte. En el chat de la web, solo las que reservó ahí mismo.
     *
     * @return array<string, mixed>
     */
    public static function refunds(AgentRun $run, string $contactId): array
    {
        $rows = Appointment::query()->where('contact_id', $contactId)->where('status', 'cancelled')->whereIn('payment_status', ['paid', 'refund_due', 'refunded'])
            ->where('updated_at', '>=', now()->subDays(self::REFUND_DAYS))->orderByDesc('updated_at')->orderByDesc('id')->limit(self::PAST)->get()
            ->filter(fn (Appointment $a) => self::known($run, $a))
            ->map(fn (Appointment $a) => array_diff_key(self::about($run, $a), ['appointment_id' => 1]) + ['refund' => RefundPolicy::told($a, BookingService::query()->find($a->service_id))]);

        return $rows->isEmpty() ? [] : ['cancelled' => $rows->values()->all(), 'cancelled_note' => 'Citas canceladas que había pagado: refund dice en qué quedó ese pago. Si pregunta, dilo tal cual, sin calcular nada ni prometer otra cosa. Si no está de acuerdo, pasa el chat al equipo.'];
    }

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        return [new AiTool(self::NAME,
            'Da el enlace para pagar lo que falta (due) de una cita que la persona reservó con un anticipo. Úsala solo cuando quiera pagarlo ya. El valor es el de la cita: no lo cambies ni lo partas. Nunca digas que ya pagó: el sistema le avisa cuando el pago entre.',
            ['type' => 'object', 'properties' => (object) ['appointment_id' => ['type' => 'string', 'description' => 'ID de la cita (de my_appointments)']], 'required' => ['appointment_id'], 'additionalProperties' => false],
            function (array $in) use ($run): array {
                $id = $in['appointment_id'] ?? null;
                $appointment = is_string($id) && $run->contact !== null ? Appointment::findByPublicId($id) : null;
                if ($appointment === null || $appointment->contact_id !== $run->contact?->id) {
                    throw new InvalidArgumentException('Esa cita no es de esta persona: usa my_appointments.');
                }
                if (! self::known($run, $appointment)) {
                    return ['ok' => false, 'note' => self::WHO];
                }
                if (! BalanceBook::payable($appointment)) {
                    return ['ok' => false, 'note' => (float) $appointment->balance_due > 0 ? 'Ya pasó el tiempo para pagarla por aquí: pasa el chat al equipo.' : 'Esa cita no tiene nada por pagar. Si la persona cree que sí, pasa el chat al equipo.'];
                }

                return $this->link($run, $appointment);
            })];
    }

    /** @return array<string, mixed> */
    private function link(AgentRun $run, Appointment $appointment): array
    {
        $about = self::about($run, $appointment);
        $due = ['due' => $appointment->balance_due, 'currency' => $appointment->currency];
        if ($run->isTest || $run->conversation === null || ! $run->organizing) {
            // No se crea nada: la página de la cita tiene el botón para pagarlo.
            return ['ok' => true] + $about + $due + ['url' => BookingSettings::manageUrl($run->workspace, (string) $appointment->manage_token), 'note' => 'Comparte url tal cual: ahí ve su cita y paga lo que falta.'];
        }
        try {
            $link = $this->charge->handle($run->workspace, $appointment);
        } catch (BalanceNotPayable $e) {
            return ['ok' => false, 'note' => $e->reason === 'processing' ? 'Ya hay un pago en proceso: dile que no pague otra vez y que le avisamos por aquí apenas se apruebe.' : 'Esa cita ya no tiene nada por pagar.'];
        } catch (BookingBusy) {
            return ['ok' => false, 'note' => 'Hay otro cambio de esa cita en curso. Dile que lo intente de nuevo en un momento.'];
        } catch (PaymentLinkFailed) {
            return ['ok' => false, 'note' => 'No se pudo crear el enlace. Dile que el equipo le ayuda con el pago y pasa el chat.'];
        }
        $run->charge = $link;
        $run->requiredLink = (string) $link->url;

        return ['ok' => true] + $about + ['due' => $link->amount, 'currency' => $link->currency, 'url' => (string) $link->url, 'note' => 'Comparte url tal cual con el valor de due.'];
    }

    /** @return array{appointment_id: string, service: string, when: string} */
    private static function about(AgentRun $run, Appointment $a): array
    {
        return ['appointment_id' => $a->publicId(), 'service' => (string) BookingService::query()->whereKey($a->service_id)->value('name'),
            'when' => ChatSlots::when($run->workspace, CarbonImmutable::instance($a->starts_at))];
    }

    /** ¿Sabemos que la cita es de quien escribe? En el chat de la web, solo si la reservó en ese mismo chat. */
    private static function known(AgentRun $run, Appointment $a): bool
    {
        return $run->channel() !== Channel::Web
            || ($run->conversation !== null && $a->payment_link_id !== null && PaymentLink::query()->whereKey($a->payment_link_id)->where('conversation_id', $run->conversation->id)->exists());
    }
}
