<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El motivo que ya viene marcado al perder un lead (0.92.0, §4), con la frase de donde salió: lo que el cliente contestó en la página de su
 * cotización, lo que la IA leyó en el chat, o que lleva días sin contestar. Nada claro, nada marcado. Una persona lo confirma: no se guarda solo.
 */
final class LostHint
{
    /** @return array{key: string, label: string, quote: string|null, from: 'quote'|'customer'|'silence'}|null */
    public static function for(Workspace $workspace, Lead $lead, LostReasons $reasons, ?LeadPending $pending = null): ?array
    {
        if (! $reasons->on || ! $lead->isOpen()) {
            return null;
        }
        $live = $reasons->live();
        $pending ??= LeadPending::for([$lead]);
        $quote = $pending->quote($lead);
        $said = $quote?->status === 'declined' ? $quote->decline_reason : null;
        if (is_string($said) && isset($live[$said])) {
            $note = trim((string) $quote?->decline_note);

            return ['key' => $said, 'label' => $live[$said], 'quote' => $note !== '' ? mb_substr($note, 0, 200) : null, 'from' => 'quote'];
        }
        $read = LeadProposals::lost($lead);

        if ($read !== null && isset($live[$read['key']])) {
            return ['key' => $read['key'], 'label' => $live[$read['key']], 'quote' => $read['quote'], 'from' => 'customer'];
        }

        // No dijo nada: lleva días sin contestar lo último que se le escribió.
        return isset($live['no_answer']) && (new StatusLine($workspace, $pending))->silentDays($lead) >= StatusLine::COLD_DAYS
            ? ['key' => 'no_answer', 'label' => $live['no_answer'], 'quote' => null, 'from' => 'silence'] : null;
    }
}
