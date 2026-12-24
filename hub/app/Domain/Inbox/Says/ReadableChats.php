<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\Conversation;

/**
 * De estos chats, los que se pueden leer para mirar qué dicen los clientes (0.93.0: «Pruébala con tus chats» y «Muchos escriben por lo
 * mismo»): sin los bloqueados ni la familia, el equipo o los proveedores.
 */
final class ReadableChats
{
    /**
     * @param  list<string>  $chats  `conversations.id` del negocio de ahora
     * @return array<string, string> chat → contacto
     */
    public static function among(array $chats): array
    {
        $out = [];
        $off = ContactRelationship::keysWithout('ai');
        foreach (array_chunk($chats, 500) as $ids) {
            $rows = Conversation::query()->whereIn('id', $ids)->whereNull('blocked_at')
                ->whereIn('contact_id', Contact::query()->select('id')->where(fn ($q) => $q->whereNull('relationship')->orWhereNotIn('relationship', $off)))->pluck('contact_id', 'id');
            foreach ($rows as $id => $contact) {
                $out[(string) $id] = (string) $contact;
            }
        }

        return $out;
    }
}
