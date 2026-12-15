<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Support\InStore;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Anula una compra en el local (0.56.0, modulos.md M13): solo administradores (lo revisa el controlador), desde el
 * historial de puntos del contacto y dentro de `InStore::VOID_DAYS` días. El libro es solo de inserción: resta los
 * mismos puntos con `reason: in_store_void` (aunque el saldo quede en negativo, como una devolución ya confirmada),
 * apuntando a la suma (`ref_type: ledger`). Anular dos veces devuelve la misma anulación.
 */
final class VoidInStorePurchase
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly DatabaseLoyaltyLedger $ledger,
        private readonly RecordAuditLog $audit,
        private readonly EvaluateTier $tiers,
    ) {}

    /** @return array{entry: LedgerEntry, created: bool} */
    public function handle(LedgerEntry $credit): array
    {
        if ($credit->kind !== 'points' || $credit->reason !== InStore::REASON || $credit->status !== 'confirmed' || $credit->points() <= 0) {
            throw ValidationException::withMessages(['entry' => __('Solo se anulan compras en el local.')]);
        }
        $key = 'in_store_void:'.$credit->id;
        $existing = LedgerEntry::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return ['entry' => $existing, 'created' => false];
        }
        if (! InStore::voidable($credit)) {
            throw ValidationException::withMessages(['entry' => __('Pasaron más de :days días: esta compra ya no se puede anular.', ['days' => InStore::VOID_DAYS])]);
        }
        $entry = $this->ledger->debitPoints($credit->contact_id, $credit->points(), InStore::VOID_REASON, $key, 'ledger', $credit->id, requireBalance: false);
        if (! $entry->wasRecentlyCreated) {
            return ['entry' => $entry, 'created' => false];
        }
        $this->audit->handle('loyalty.in_store_voided', $entry, [
            'contact' => Contact::query()->find($credit->contact_id)?->publicId(),
            'entry' => $credit->publicId(),
            'points' => $credit->points(),
        ], $this->current->id());
        try {
            $this->tiers->handle($entry->contact_id);
        } catch (Throwable $e) {
            report($e);
        }

        return ['entry' => $entry, 'created' => true];
    }
}
