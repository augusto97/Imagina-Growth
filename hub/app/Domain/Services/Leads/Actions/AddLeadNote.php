<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadViewer;

/** Una nota del equipo en la historia del lead. Puede traer datos personales: se guarda cifrada. */
final class AddLeadNote
{
    public const MAX = 5000;

    public function handle(LeadViewer $who, Lead $lead, string $body): void
    {
        LeadActivity::log($lead, 'note', $who->actor(), ['body' => encrypt(trim($body))]);
        $lead->forceFill(['last_activity_at' => now()])->save();
    }
}
