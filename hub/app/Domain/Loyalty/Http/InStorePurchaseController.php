<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Http;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Loyalty\Actions\CreditInStorePurchase;
use App\Domain\Loyalty\Actions\VoidInStorePurchase;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Support\InStore;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Compras en el local (0.56.0, modulos.md M13). Sumar: quien atiende el chat (`InboxAccess`: `useInbox` y la
 * conversación a la vista), con el valor, una nota opcional y la clave de idempotencia del panel. Anular: solo
 * administradores (`manageWorkspace`), desde el libro del contacto y dentro de `InStore::VOID_DAYS` días.
 */
final class InStorePurchaseController
{
    public function __construct(private readonly InboxAccess $access, private readonly DatabaseLoyaltyLedger $ledger) {}

    /** POST inbox/conversations/{id}/in-store-purchases {amount, note?, idempotency_key} */
    public function store(Request $request, string $conversation, CreditInStorePurchase $credit): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:300'],
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'],
        ]);
        $contact = Contact::query()->find($c->contact_id) ?? abort(404);
        $result = $credit->handle($contact, (string) $data['amount'], $data['note'] ?? null, $data['idempotency_key']);

        return response()->json([
            'entry' => LoyaltyPresenter::entry($result['entry']),
            'points' => $result['entry']->points(),
            'balance' => $this->ledger->pointsBalance($contact->id),
        ], $result['created'] ? 201 : 200);
    }

    /** POST loyalty/contacts/{contact}/in-store-purchases/{entry}/void */
    public function void(string $contact, string $entry, VoidInStorePurchase $void): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $model = ContactAccess::find($contact);
        $id = PrefixedId::decode(LedgerEntry::ID_PREFIX, $entry);
        $credit = LedgerEntry::query()->whereKey($id ?? '-')->where('contact_id', $model->id)->where('reason', InStore::REASON)->first() ?? abort(404);
        $result = $void->handle($credit);

        return response()->json([
            'entry' => LoyaltyPresenter::entry($result['entry']),
            'balance' => $this->ledger->pointsBalance($model->id),
        ], $result['created'] ? 201 : 200);
    }
}
