<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Models\Contact;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Reglas de acceso a contactos por rol (modulos.md M01): owner, admin y
 * marketing ven todos; agent solo los asignados (sus conversaciones, sus leads y
 * las personas que agregó). Los datos de contacto se enmascaran salvo para quien puede exportar.
 */
final class ContactAccess
{
    /** @param Builder<Contact> $query */
    public static function scope(Builder $query): void
    {
        if (Gate::allows('ws.viewAllContacts')) {
            return;
        }
        // Rol agente (M01, M11): los contactos con una conversación de la bandeja asignada a la persona, los de un lead suyo
        // (0.78.0: veía el lead en el embudo, pero no podía abrir a la persona ni agendarle una cita)…
        $userId = auth()->id();
        if ($userId === null) {
            $query->whereRaw('1 = 0');

            return;
        }
        // …y las que agregó a mano (K1: «Nueva persona», «Nueva cita», «Nuevo lead»).
        $query->where(fn (Builder $w) => $w->whereExists(fn ($q) => $q->selectRaw('1')->from('conversations')
            ->whereColumn('conversations.contact_id', 'contacts.id')
            ->where('conversations.assignee_id', (string) $userId))
            ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('leads')
                ->whereColumn('leads.workspace_id', 'contacts.workspace_id')->whereColumn('leads.contact_id', 'contacts.id')
                ->where('leads.owner_id', (string) $userId))
            ->orWhereRaw('JSON_VALUE(contacts.first_source, \'$.by\') = ?', ['usr_'.$userId]));
    }

    /** Busca un contacto vigente al que la persona tiene acceso, o 404. */
    public static function find(string $publicId): Contact
    {
        Gate::authorize('ws.viewAssignedContacts');
        $id = PrefixedId::decode(Contact::ID_PREFIX, $publicId);
        $query = Contact::query()->whereKey($id ?? '-');
        self::scope($query);

        return $query->first() ?? abort(404);
    }

    public static function canSeePii(): bool
    {
        return Gate::allows('ws.exportContacts');
    }

    public static function email(?string $email): ?string
    {
        return $email === null ? null : (self::canSeePii() ? $email : Pii::maskEmail($email));
    }

    public static function phone(?string $phone): ?string
    {
        return $phone === null ? null : (self::canSeePii() ? $phone : Pii::maskPhone($phone));
    }
}
