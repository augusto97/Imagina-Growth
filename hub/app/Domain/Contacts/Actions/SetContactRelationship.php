<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Services\Leads\Actions\DismissLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use InvalidArgumentException;

/**
 * Marca qué es un contacto para el negocio (lote 0.4.2): cliente, familia o amigos, equipo, proveedor o un tipo propio
 * del espacio de trabajo (0.11.0), o lo deja sin definir (deshacer). Al marcarlo como no comercial, sus leads abiertos salen del embudo sin contar como perdidos
 * (`DismissLead`) y sus chats dejan de proponerse como leads; los ganados y perdidos quedan como historia. Corre con el
 * espacio de trabajo activo.
 */
final class SetContactRelationship
{
    public function __construct(private readonly DismissLead $dismiss, private readonly RecordAuditLog $audit) {}

    /** @return array{relationship: string|null, dismissed_leads: int} */
    public function handle(Contact $contact, ?string $relationship, ?string $userId = null): array
    {
        if ($relationship !== null && ! ContactRelationship::valid($relationship)) {
            throw new InvalidArgumentException("Relación desconocida: {$relationship}");
        }
        $before = $contact->getAttribute('relationship');
        $contact->forceFill([
            'relationship' => $relationship,
            'relationship_set_by' => $relationship === null ? null : $userId,
            'relationship_set_at' => $relationship === null ? null : now(),
        ])->save();

        $dismissed = 0;
        if (! ContactRelationship::isBusiness($relationship)) {
            Conversation::query()->where('contact_id', $contact->id)->whereNotNull('lead_suggested_at')->update(['lead_suggested_at' => null]);
            $open = Lead::query()->where('contact_id', $contact->id)->whereNull('won_at')->whereNull('lost_at')->get();
            foreach ($open as $lead) {
                $this->dismiss->handle($lead, 'relationship_'.$relationship, $userId);
                $dismissed++;
            }
        }
        if ($before !== $relationship) {
            $this->audit->handle('contact.relationship_changed', $contact, ['from' => $before, 'to' => $relationship, 'dismissed_leads' => $dismissed],
                $contact->workspace_id, null, $userId);
            SegmentSignals::profileChanged($contact->workspace_id, $contact->id);
        }

        return ['relationship' => $relationship, 'dismissed_leads' => $dismissed];
    }
}
