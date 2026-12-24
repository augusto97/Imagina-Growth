<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Exceptions\LinkNotCreated;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Payments\Support\PaymentUrls;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Crea un enlace de pago o de anticipo (0.51.0) con la pasarela del negocio, desde un chat (`created_via = inbox`) o un
 * lead (`lead`). El enlace va con el lead de la persona (el que se pasa, el abierto o, para el saldo, el que ganó su
 * anticipo) para que al pagarse lo gane o sume a su valor. Vence
 * a las `hours` horas (de 1 a 720; 72 si no se dice). Si la pasarela no lo crea, el enlace se borra y la falla sube con su
 * motivo: nunca queda un enlace a medias.
 *
 * El de una hora apartada (0.79.0, `via = booking`) vence justo cuando se acaba el tiempo para pagar (`expires_at`), dice de
 * qué cita es (`booking_id`), vuelve a su página al terminar (`return_url`) y no busca lead (`lead: false`): solo lleva el que
 * nació de esa cita. El del saldo de una cita (0.82.0, `balance_for`) tampoco lo busca: va con el de su anticipo. El de un paquete de
 * sesiones (0.83.0, `package_purchase_id`, `SellPackage`) busca lead como cualquier cobro; el de una cotización (0.92.0, `sales_quote_id`), que solo
 * crea `QuoteCharge`, también.
 *
 * Con `client_id` (0.84.0, el que manda el panel), repetir el mismo cobro devuelve el enlace que ya se creó: si la respuesta se
 * perdió y se toca otra vez, la persona no recibe dos enlaces que podría pagar por separado.
 */
final class CreatePaymentLink
{
    public const DEFAULT_HOURS = 72;

    public const MAX_HOURS = 720;

    public const MAX_AMOUNT = 999999999;

    /** Días en los que el saldo de un anticipo pagado va al mismo lead. */
    public const BALANCE_DAYS = 90;

    public function __construct(private readonly Gateways $gateways, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array{kind?: string, concept: string, amount: string|int|float, hours?: int|null, account_id?: string|null, expires_at?: CarbonInterface|null, booking_id?: string|null, balance_for?: string|null, package_purchase_id?: string|null, sales_quote_id?: string|null, sales_quote_version?: int|null, return_url?: string|null, lead?: false, client_id?: string|null}  $input
     */
    public function handle(Contact $contact, ?Conversation $conversation, ?Lead $lead, array $input, string $via, ?string $userId): PaymentLink
    {
        $clientId = $input['client_id'] ?? null;
        if ($clientId === null || $clientId === '') {
            return $this->make($contact, $conversation, $lead, $input, $via, $userId);
        }

        // Uno a la vez: el segundo espera a que la pasarela le responda al primero y se lleva ese mismo enlace.
        return Cache::lock(RedisKey::for($contact->workspace_id, 'paylink:new:'.$clientId), 60)->block(30, fn (): PaymentLink => PaymentLink::query()->where('client_id', $clientId)->where('contact_id', $contact->id)->first()
            ?? $this->make($contact, $conversation, $lead, $input, $via, $userId));
    }

    /**
     * @param  array{kind?: string, concept: string, amount: string|int|float, hours?: int|null, account_id?: string|null, expires_at?: CarbonInterface|null, booking_id?: string|null, balance_for?: string|null, package_purchase_id?: string|null, sales_quote_id?: string|null, sales_quote_version?: int|null, return_url?: string|null, lead?: false, client_id?: string|null}  $input
     */
    private function make(Contact $contact, ?Conversation $conversation, ?Lead $lead, array $input, string $via, ?string $userId): PaymentLink
    {
        $account = self::account($input['account_id'] ?? null);
        $amount = Decimal::of($input['amount']);
        if ((float) $amount <= 0 || (float) $amount > self::MAX_AMOUNT) {
            throw ValidationException::withMessages(['amount' => __('Escribe un valor mayor que cero.')]);
        }
        $concept = trim(preg_replace('/\s+/u', ' ', (string) $input['concept']) ?? '');
        if ($concept === '') {
            throw ValidationException::withMessages(['concept' => __('Escribe qué se cobra.')]);
        }
        $kind = match (true) {
            isset($input['balance_for']) => PaymentLink::BALANCE,
            in_array($input['kind'] ?? null, PaymentLink::KINDS, true) => (string) ($input['kind'] ?? 'payment'),
            default => 'payment',
        };
        $hours = max(1, min(self::MAX_HOURS, (int) ($input['hours'] ?? self::DEFAULT_HOURS)));
        if (($input['lead'] ?? null) !== false) {
            $lead ??= UpdateLeadBrief::openLead($contact->id) ?? self::depositLead($contact);
        }

        $link = PaymentLink::query()->create([
            'workspace_id' => $contact->workspace_id, 'payment_account_id' => $account->id, 'provider' => $account->provider,
            'contact_id' => $contact->id, 'conversation_id' => $conversation?->id, 'lead_id' => $lead?->id,
            'kind' => $kind, 'concept' => mb_substr($concept, 0, 120), 'amount' => $amount, 'currency' => $account->currency,
            'status' => 'pending', 'expires_at' => $input['expires_at'] ?? now()->addHours($hours), 'created_via' => $via, 'created_by' => $userId,
            'booking_id' => $input['booking_id'] ?? null, 'balance_for' => $input['balance_for'] ?? null, 'package_purchase_id' => $input['package_purchase_id'] ?? null,
            'sales_quote_id' => $input['sales_quote_id'] ?? null, 'sales_quote_version' => $input['sales_quote_version'] ?? null,
            'client_id' => ($input['client_id'] ?? '') !== '' ? $input['client_id'] : null,
        ]);
        try {
            $made = $this->gateways->for($account->provider)->createLink($account, $link, PaymentUrls::webhook($account), $input['return_url'] ?? null);
        } catch (PaymentGatewayException $e) {
            $link->delete();
            if ($e->reason === 'invalid_keys') {
                $account->forceFill(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255)])->save();
            }
            throw LinkNotCreated::because($e, self::providerName($account));
        }
        $link->forceFill(['external_id' => mb_substr($made['external_id'], 0, 64), 'url' => mb_substr($made['url'], 0, 500)])->save();
        $this->audit->handle('payments.link_created', $link, [
            'link' => $link->publicId(), 'provider' => $link->provider, 'kind' => $kind, 'amount' => $amount, 'currency' => $link->currency, 'via' => $via,
        ], $link->workspace_id, null, $userId);

        return $link;
    }

    /**
     * El saldo de un anticipo: sin lead abierto, el lead que ganó el último anticipo pagado de la persona en los últimos
     * `BALANCE_DAYS` días (si no lo ganó un pedido), para que el saldo sume en ese mismo lead. El anticipo de una cita no
     * cuenta aquí (0.82.0): su saldo se cobra desde ella, y otro cobro de esa persona no es de esa venta.
     */
    private static function depositLead(Contact $contact): ?Lead
    {
        $leadId = PaymentLink::query()->where('contact_id', $contact->id)->where('kind', 'deposit')->whereNull('booking_id')->where('status', 'paid')
            ->where('counts_in', 'lead')->whereNotNull('lead_id')->where('paid_at', '>=', now()->subDays(self::BALANCE_DAYS))
            ->orderByDesc('paid_at')->value('lead_id');
        $lead = is_string($leadId) ? Lead::query()->find($leadId) : null;

        return $lead !== null && $lead->won_order_id === null && $lead->lost_at === null ? $lead : null;
    }

    /** La cuenta pedida o la preferida, activa; si no hay, el error que dice dónde conectarla. */
    private static function account(?string $publicId): PaymentAccount
    {
        $account = $publicId !== null && $publicId !== '' ? PaymentAccount::findByPublicId($publicId) : PaymentAccount::preferred();
        if ($account === null || ! $account->isActive()) {
            throw ValidationException::withMessages(['account' => PaymentTexts::connectFirst((string) (app(CurrentWorkspace::class)->get()->currency ?: 'COP'))]);
        }

        return $account;
    }

    private static function providerName(PaymentAccount $account): string
    {
        return $account->provider === PaymentAccount::WOMPI ? 'Wompi' : 'Mercado Pago';
    }
}
