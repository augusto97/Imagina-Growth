<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;

/**
 * Corregir por qué se perdió uno que ya está perdido (0.92.0), desde el panel o desde Claude y ChatGPT: queda en su historia y deja de ser de
 * los que se agruparon solos.
 */
final class SetLostReason
{
    /** @param string|null $key un motivo de la lista del negocio */
    public function handle(LostReasons $list, Lead $lead, ?string $key, ?string $text, string $actor): void
    {
        [$key, $detail] = $list->read($key, $text);
        if ($key === $lead->lost_reason_key && $detail === $lead->lost_reason) {
            return;
        }
        $lead->forceFill(['lost_reason_key' => $key, 'lost_reason' => $detail, 'lost_reason_batch' => null])->save();
        LeadActivity::log($lead, 'lost_reason', $actor, array_filter(['reason' => $detail, 'reason_key' => $key, 'reason_label' => $list->label($key)], fn ($v) => $v !== null));
    }
}
