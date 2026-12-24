<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Support\Facades\Cache;

/**
 * El enlace de un cobro que manda la IA (0.80.0). Desde la 0.90.0 está aparte porque también lo crea `Runners\Own\ChargeRunner`, cuando
 * el cobro lo confirma el cliente o lo autoriza el equipo: el que ya estaba pendiente por lo mismo se manda otra vez, y los topes por
 * persona y por día son de lo que la IA cobra sin que una persona lo autorice.
 */
final class AgentPaymentLink
{
    public function __construct(private readonly CreatePaymentLink $create) {}

    /**
     * Uno a la vez en el negocio: dos mensajes seguidos de la persona no crean dos cobros ni se saltan el tope.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function locked(string $workspaceId, callable $do): mixed
    {
        return Cache::lock('agent-charge:'.$workspaceId, 30)->block(10, $do);
    }

    /** El que la persona ya tenía por lo mismo y todavía puede pagar. */
    public static function pending(Contact $contact, string $accountId, string $kind, string $concept, string $amount): ?PaymentLink
    {
        return PaymentLink::query()->where('contact_id', $contact->id)->where('payment_account_id', $accountId)->where('status', 'pending')->whereNull('booking_id')->whereNull('balance_for')->whereNull('package_purchase_id')->whereNull('sales_quote_id')
            ->where('kind', $kind)->where('concept', $concept)->where('amount', $amount)->whereNotNull('url')
            ->where('expires_at', '>', now()->addHour())->latest('created_at')->first();
    }

    /**
     * ¿La IA ya mandó todos los que puede hoy, a esa persona o en total? Los que autorizó alguien del equipo no cuentan.
     *
     * @param  array{enabled: bool, currency: string|null, per_person: int, per_day: int, items: list<array<string, mixed>>}  $rules
     */
    public static function limited(Contact $contact, array $rules): bool
    {
        $made = fn () => PaymentLink::query()->where('workspace_id', $contact->workspace_id)->where('created_via', 'ai')->whereNull('created_by')->where('created_at', '>', now()->subDay());

        return $made()->where('contact_id', $contact->id)->count() >= $rules['per_person'] || $made()->count() >= $rules['per_day'];
    }

    /** @param  string|null  $userId  quien lo autorizó, si lo autorizó el equipo */
    public function create(Contact $contact, ?Conversation $conversation, string $kind, string $concept, string $amount, ?string $userId = null): PaymentLink
    {
        return $this->create->handle($contact, $conversation, null, ['kind' => $kind, 'concept' => $concept, 'amount' => $amount], 'ai', $userId);
    }
}
