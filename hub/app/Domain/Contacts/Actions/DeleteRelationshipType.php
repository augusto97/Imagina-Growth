<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Borra un tipo de contacto propio (0.11.0): los contactos que lo tenían quedan sin marcar (como antes de marcarlos) y
 * el tipo desaparece del menú. Corre con el espacio de trabajo activo.
 */
final class DeleteRelationshipType
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @return int cuántos contactos quedaron sin marcar */
    public function handle(ContactRelationshipType $type, ?string $userId = null): int
    {
        $released = DB::transaction(function () use ($type): int {
            $count = Contact::query()->where('relationship', $type->key)
                ->update(['relationship' => null, 'relationship_set_by' => null, 'relationship_set_at' => null]);
            $type->delete();

            return $count;
        });
        $this->audit->handle('contact.relationship_type_deleted', $type, ['key' => $type->key, 'name' => $type->name, 'contacts' => $released],
            $type->workspace_id, null, $userId);
        ContactRelationship::forget($type->workspace_id);

        return $released;
    }
}
