<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;

/**
 * En qué lead actúan los pasos de una automatización (0.93.0): si empezó porque un lead lleva mucho en una etapa, en ese y en ningún otro; si
 * no, en el abierto más reciente de la persona, como siempre.
 */
final class RunLead
{
    public static function of(FlowRun $run): ?Lead
    {
        if ((($run->context ?? [])['watch']['subject'] ?? null) !== 'lead') {
            return UpdateLeadBrief::openLead($run->contact_id);
        }
        $lead = Lead::query()->find(WatchedRun::thing($run));

        return $lead !== null && $lead->isOpen() ? $lead : null;
    }
}
