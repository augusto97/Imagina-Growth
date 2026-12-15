<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Support\InStore;
use App\Domain\Loyalty\Support\MoneyText;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Sumar compra en el local» desde la bandeja (0.56.0, modulos.md M13): acredita los puntos de una compra hecha en el
 * local con el libro (`reason: in_store`, confirmados, con el vencimiento del programa) y la regla de `InStore::points`.
 * Pide el programa activo y la opción encendida, y el valor no pasa del tope por compra. Idempotente por la clave que
 * manda el panel: la misma clave devuelve la misma suma sin volver a auditar. No crea pedido ni venta atribuida.
 */
final class CreditInStorePurchase
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly DatabaseLoyaltyLedger $ledger,
        private readonly RecordAuditLog $audit,
        private readonly EvaluateTier $tiers,
    ) {}

    /** @return array{entry: LedgerEntry, created: bool} */
    public function handle(Contact $contact, string $amount, ?string $note, string $idempotencyKey): array
    {
        $workspace = $this->current->get();
        $key = 'in_store:'.$contact->id.':'.$idempotencyKey;
        $existing = LedgerEntry::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return ['entry' => $existing, 'created' => false];
        }
        $program = LoyaltyProgram::query()->first();
        $settings = InStore::of($program);
        if ($program === null || ! $program->isActive()) {
            throw ValidationException::withMessages(['amount' => __('El programa de puntos no está activo.')]);
        }
        if (! $settings['enabled'] || $settings['max_amount'] === null) {
            throw ValidationException::withMessages(['amount' => __('Sumar compras en el local está apagado en el programa de puntos.')]);
        }
        $amount = Decimal::of($amount);
        if ((float) $amount > (float) $settings['max_amount']) {
            throw ValidationException::withMessages(['amount' => __('El valor no puede pasar de :max por compra.', [
                'max' => MoneyText::format($settings['max_amount'], $workspace->currency, $workspace->locale ?: 'es-CO'),
            ])]);
        }

        // Dos clics a la vez con la misma clave: uno acredita y el otro recibe la misma suma.
        return Cache::lock('igr:in-store:'.hash('sha256', $workspace->id.'|'.$key), 15)->block(8, function () use ($contact, $program, $amount, $note, $key, $workspace): array {
            $again = LedgerEntry::query()->where('idempotency_key', $key)->first();
            if ($again !== null) {
                return ['entry' => $again, 'created' => false];
            }
            $rules = $program->rules();
            $campaign = $rules->campaignMultiplier(CarbonImmutable::now(), $workspace->timezone ?: 'America/Bogota');
            $points = InStore::points($rules, $amount, InStore::tierMultiplier($contact), $campaign);
            if ($points <= 0) {
                throw ValidationException::withMessages(['amount' => __('Con ese valor no se ganan puntos.')]);
            }
            $id = $this->ledger->earnPoints($contact->id, $points, InStore::REASON, $key, InStore::REASON);
            $entry = $id !== null ? LedgerEntry::query()->find($id) : null;
            if ($entry === null) {
                throw ValidationException::withMessages(['amount' => __('No pudimos sumar los puntos. Intenta de nuevo.')]);
            }
            $clean = $note !== null ? trim($note) : '';
            $this->audit->handle('loyalty.in_store_credited', $entry, array_filter([
                'contact' => $contact->publicId(),
                'amount' => $amount,
                'points' => $points,
                // La nota es texto libre: sin correos ni números largos (teléfonos, documentos).
                'note' => $clean !== '' ? Pii::scrub($clean) : null,
            ], fn ($v) => $v !== null), $workspace->id);
            try {
                $this->tiers->handle($entry->contact_id);
            } catch (Throwable $e) {
                // El nivel se recalcula también cada noche: un fallo aquí no deshace la suma.
                report($e);
            }

            return ['entry' => $entry, 'created' => true];
        });
    }
}
