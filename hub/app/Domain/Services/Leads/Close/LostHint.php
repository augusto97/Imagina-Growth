<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;

/**
 * El motivo que ya viene marcado al perder un lead (0.92.0, §4), con la frase de donde salió: lo que el cliente contestó en la página de su cotización
 * o lo que la IA leyó en el chat. Nada claro, nada marcado. Una persona lo confirma: no se guarda solo.
 */
final class LostHint
{
    /** @return array{key: string, label: string, quote: string|null, from: 'quote'|'customer'}|null */
    public static function for(Lead $lead, LostReasons $reasons, ?LeadPending $pending = null): ?array
    {
        if (! $reasons->on || ! $lead->isOpen()) {
            return null;
        }
        $live = $reasons->live();
        $quote = ($pending ?? LeadPending::for([$lead]))->quote($lead);
        $said = $quote?->status === 'declined' ? $quote->decline_reason : null;
        if (is_string($said) && isset($live[$said])) {
            $note = trim((string) $quote?->decline_note);

            return ['key' => $said, 'label' => $live[$said], 'quote' => $note !== '' ? mb_substr($note, 0, 200) : null, 'from' => 'quote'];
        }
        $read = LeadProposals::lost($lead);

        return $read !== null && isset($live[$read['key']]) ? ['key' => $read['key'], 'label' => $live[$read['key']], 'quote' => $read['quote'], 'from' => 'customer'] : null;
    }
}
