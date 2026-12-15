<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use App\Domain\Loyalty\Models\LedgerEntry;

/**
 * El historial de puntos que ve la persona en «Mis recompensas» (0.30.0, revisión de módulos W6): los últimos
 * movimientos de puntos con su fecha, los puntos (con signo), qué fue en palabras y en qué quedó. Una compra pendiente y
 * su confirmación son una sola línea (la confirmación es hija de la pendiente, `parent_id`): `pending` mientras no se
 * confirma, `confirmed` al confirmarse y `reversed` si se anuló (devolución). Sin datos de pedidos ni de otras personas.
 */
final class MemberHistory
{
    public const LIMIT = 10;

    /** @return list<array{date: string, points: int, label: string, state: string}> */
    public static function for(string $contactId, string $timezone): array
    {
        $entries = LedgerEntry::query()->where('contact_id', $contactId)->where('kind', 'points')->whereNull('parent_id')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get();
        if ($entries->isEmpty()) {
            return [];
        }
        // Cómo terminó cada pendiente: la confirmación o la anulación que cuelga de ella.
        $settled = LedgerEntry::query()->whereIn('parent_id', $entries->where('status', 'pending')->pluck('id')->all())
            ->where('idempotency_key', 'like', 'settle:%')->pluck('status', 'parent_id');

        $rows = [];
        foreach ($entries as $e) {
            $state = $e->status === 'pending' ? (string) ($settled[$e->id] ?? 'pending') : $e->status;
            $rows[] = [
                'date' => ($e->created_at ?? now())->setTimezone($timezone)->toDateString(),
                'points' => $e->points(),
                'label' => self::label($e->reason, $e->points()),
                'state' => in_array($state, ['pending', 'confirmed', 'reversed', 'expired'], true) ? $state : 'confirmed',
            ];
        }

        return $rows;
    }

    /** Qué fue, en palabras de la persona. */
    public static function label(string $reason, int $points): string
    {
        return match ($reason) {
            'order' => __('Tu compra'),
            InStore::REASON => __('Compra en el local'),
            InStore::VOID_REASON => __('Anulamos una compra en el local'),
            'signup' => __('Creaste tu cuenta'),
            'birthday' => __('Regalo de cumpleaños'),
            'review' => __('Dejaste una reseña'),
            'review_media' => __('Reseña con foto o video'),
            'referral' => __('Invitaste a un amigo'),
            'profile' => __('Completaste tu perfil'),
            'campaign' => __('Puntos extra'),
            'refund' => __('Devolución de una compra'),
            'redeem' => __('Canjeaste una recompensa'),
            'redeem_undo' => __('Te devolvimos un canje'),
            'expiry' => __('Vencieron'),
            'merge' => __('Unimos tus cuentas'),
            default => $points >= 0 ? __('Puntos de regalo') : __('Ajuste'),
        };
    }
}
