<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Pii\BlindIndex;
use DateTimeInterface;

/**
 * Cómo quedó lo que se trajo (0.92.0): la huella de lo que una persona puede cambiar. Al deshacer, si ya no es la misma, alguien lo tocó y
 * se deja. No cuenta lo que se recalcula solo (el puntaje, el RFM, la última visita).
 */
final class Marks
{
    public static function lead(Lead $lead): string
    {
        return self::of($lead->workspace_id, [$lead->pipeline_id, $lead->stage, $lead->service, $lead->value_ws !== null ? number_format((float) $lead->value_ws, 2, '.', '') : null, $lead->owner_id, $lead->next_step,
            $lead->next_step_at, $lead->won_at, $lead->lost_at, $lead->lost_reason, $lead->lost_reason_batch === null ? $lead->lost_reason_key : null, ...array_map(fn (string $field) => LeadBrief::value($lead->brief, $field), LeadBrief::FIELDS)]);
    }

    public static function contact(Contact $contact): string
    {
        return self::of($contact->workspace_id, [$contact->first_name, $contact->last_name, $contact->email_bidx, $contact->phone_bidx, ...array_map($contact->getAttribute(...),
            ['city', 'region_code', 'country', 'birthday', 'renewal_at', 'tags', 'custom_attributes', 'relationship', 'merged_into_id'])]);
    }

    /** @param  list<mixed>  $values */
    private static function of(string $workspaceId, array $values): string
    {
        $plain = array_map(fn (mixed $value) => match (true) {
            $value instanceof DateTimeInterface => $value->getTimestamp(),
            $value === '', $value === [] => null,
            default => $value,
        }, $values);

        return BlindIndex::value($workspaceId, 'lead_import_mark', (string) json_encode($plain, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
