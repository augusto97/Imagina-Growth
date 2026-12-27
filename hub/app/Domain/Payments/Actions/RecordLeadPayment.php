<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Anotar un pago» en un lead (0.85.0, modulos.md M18): lo que pagó por fuera de la plataforma, en efectivo, por transferencia o con
 * datáfono. Es un cobro como los demás, ya pagado y sin pasarela (`provider = manual`): gana el lead si estaba abierto, cuenta en las
 * ventas el día en que se anota (`LeadMoney`) y sale en «Cobros». Un lead que ganó un pedido no los lleva: su venta es el pedido.
 *
 * Deshacerlo corrige lo que se anotó mal: no devuelve dinero. Quien puede abrir el lead lo hace las primeras `UNDO_HOURS` horas; después,
 * quien administra los servicios.
 */
final class RecordLeadPayment
{
    public const UNDO_HOURS = 24;

    public function __construct(
        private readonly SettlePaymentLink $settle,
        private readonly ReversePaymentLink $reverse,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string  $method  uno de `PaymentTexts::MANUAL_METHODS`
     * @param  string  $clientId  el del formulario: repetirlo (dos toques, la red que falla) no anota otro pago
     * @param  string|null  $userId  null si lo confirmó sola la app (0.96.0)
     * @param  string|null  $value  de cuánto es el negocio completo, si se dijo: lo que falta es la diferencia
     * @param  CarbonImmutable|null  $paidAt  cuándo pagó, si se sabe (0.96.0: lo dice el banco); si no, ahora
     *
     * @throws ValidationException
     */
    public function handle(Workspace $ws, Lead $lead, string $amount, string $method, ?string $note, ?string $userId, string $clientId, ?string $value = null, ?CarbonImmutable $paidAt = null): PaymentLink
    {
        return Cache::lock(RedisKey::for($ws->id, 'lead:payment:'.$lead->id), 30)->block(10, function () use ($ws, $lead, $amount, $method, $note, $userId, $clientId, $value, $paidAt): PaymentLink {
            $same = PaymentLink::query()->where('client_id', $clientId)->where('lead_id', $lead->id)->first();
            if ($same !== null) {
                return $same;
            }
            if ($lead->refresh()->won_order_id !== null) {
                throw ValidationException::withMessages(['status' => __('Esta venta es la de su pedido en la tienda: lo que paga se registra en ese pedido.')]);
            }
            $amount = Decimal::of($amount);
            if ((float) $amount <= 0 || (float) $amount > CreatePaymentLink::MAX_AMOUNT) {
                throw ValidationException::withMessages(['amount' => __('Escribe un valor mayor que cero.')]);
            }
            $value = $value !== null ? Decimal::of($value) : null;
            if ($value !== null && $value !== $lead->value_ws) {
                $lead->forceFill(['value_ws' => $value])->save();
                LeadActivity::log($lead, 'value', $userId ?? 'system', ['value' => $value]);
            }
            $link = $this->register($ws, $lead, $amount, $method, $note, $userId, $clientId, $paidAt);
            $this->audit->handle('payments.recorded', $link, [
                'link' => $link->publicId(), 'lead' => $lead->publicId(), 'amount' => $amount, 'currency' => $link->currency, 'method' => $method,
            ], $ws->id, null, $userId);

            return $link->refresh();
        });
    }

    /** ¿Es un pago que se anotó en un lead, o en una cotización (0.92.0, `QuoteCharge::record`)? */
    public static function is(PaymentLink $link): bool
    {
        return $link->provider === PaymentLink::MANUAL && (($link->created_via === 'lead' && $link->lead_id !== null) || $link->sales_quote_id !== null);
    }

    /** ¿Lo puede deshacer quien lo pregunta? @param bool $manages administra los servicios del negocio */
    public static function canUndo(PaymentLink $link, bool $manages): bool
    {
        return self::is($link) && $link->status === 'paid' && ($manages || $link->created_at?->gt(now()->subHours(self::UNDO_HOURS)) === true);
    }

    /** @throws ValidationException ya se había deshecho */
    public function undo(PaymentLink $link, string $userId): void
    {
        if (! self::is($link) || ! $this->reverse->undo($link)) {
            throw ValidationException::withMessages(['status' => __('Ese pago ya se deshizo.')]);
        }
        $this->audit->handle('payments.record_undone', $link, [
            'link' => $link->publicId(), 'amount' => Decimal::of($link->paid_amount ?? $link->amount), 'currency' => $link->currency,
        ], $link->workspace_id, null, $userId);
    }

    private function register(Workspace $ws, Lead $lead, string $amount, string $method, ?string $note, ?string $userId, string $clientId, ?CarbonImmutable $paidAt): PaymentLink
    {
        $note = trim((string) $note);
        $service = trim((string) $lead->service);
        $link = PaymentLink::query()->create([
            'workspace_id' => $ws->id, 'provider' => PaymentLink::MANUAL, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'kind' => 'payment',
            'concept' => mb_substr($service !== '' ? $service : (string) __('Pago en el negocio'), 0, 120),
            'amount' => $amount, 'currency' => (string) ($ws->currency ?: 'COP'), 'status' => 'pending', 'created_via' => 'lead', 'created_by' => $userId,
            'client_id' => $clientId, 'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
            // Nunca espera un pago: si algo se corta aquí, vence en la siguiente revisión en vez de quedar «pendiente».
            'expires_at' => now(),
        ]);
        try {
            $this->settle->handle($link, new GatewayPayment('manual:'.$link->id, 'approved', $amount, $link->currency, $method, $paidAt ?? now()->toImmutable()));
        } catch (Throwable $e) {
            if ($link->refresh()->status !== 'paid') {
                $link->delete();
            }
            throw $e;
        }

        return $link;
    }
}
