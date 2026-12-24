<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;

/**
 * De quién es ese correo o ese WhatsApp. Primero la persona que el sistema ya tiene como dueña de ese dato (a la que le llegan sus
 * pedidos); si no hay, la del mismo chat y, por último, la que se vio más reciente. Si está en varias fichas, el equipo lo ve en el
 * chat (`others`): aquí no se une a nadie.
 */
final class CheckPerson
{
    /** Lo que dice que una ficha es de alguien, y no de un navegador. */
    private const PERSONAL = ['email_hash', 'phone_hash', 'customer_ref'];

    /** @return array{contact: Contact|null, others: int} */
    public static function find(string $channel, string $bidx, ?string $inChat = null): array
    {
        [$identity, $column] = $channel === WebChatCheck::WHATSAPP ? ['phone_hash', 'phone_bidx'] : ['email_hash', 'email_bidx'];
        $owner = ContactIdentity::query()->where('type', $identity)->where('value', $bidx)->value('contact_id');
        $owner = is_string($owner) ? self::live($owner) : null;
        $holders = Contact::query()->where($column, $bidx)->whereNull('merged_into_id')->orderByDesc('last_seen_at')->orderByDesc('id')->limit(10)->get();
        $contact = $owner ?? $holders->firstWhere('id', $inChat) ?? $holders->first();

        return ['contact' => $contact, 'others' => $contact === null ? 0 : $holders->where('id', '!=', $contact->id)->count()];
    }

    /** ¿La ficha es de alguien (tiene correo, teléfono o cuenta en la tienda) y no solo de un navegador? */
    public static function isSomeone(Contact $contact): bool
    {
        return $contact->email_bidx !== null || $contact->phone_bidx !== null
            || ContactIdentity::query()->where('contact_id', $contact->id)->whereIn('type', self::PERSONAL)->exists();
    }

    /**
     * ¿Los datos de esa ficha se conocieron en este chat, hoy? Entonces los dejó quien está escribiendo: antes no era de nadie. Pasado un
     * día (lo mismo que vale un código), en ese navegador ya puede haber otra persona.
     */
    public static function metHere(Contact $contact, Conversation $chat): bool
    {
        $since = max($chat->created_at?->getTimestamp() ?? 0, now()->subHours(CheckRules::get('valid_hours', 24))->getTimestamp());
        $known = ContactIdentity::query()->where('contact_id', $contact->id)->whereIn('type', self::PERSONAL)->get(['type', 'value', 'first_seen_at']);
        $has = fn (?string $bidx, string $type): bool => $bidx === null || $known->contains(fn (ContactIdentity $i): bool => $i->type === $type && $i->value === $bidx);

        return $known->isNotEmpty() && $known->every(fn (ContactIdentity $i): bool => ($i->first_seen_at?->getTimestamp() ?? 0) >= $since)
            && $has($contact->email_bidx, 'email_hash') && $has($contact->phone_bidx, 'phone_hash');
    }

    /** La persona de hoy: si la unieron con otra, la que quedó; null si la borraron. */
    public static function live(?string $contactId): ?Contact
    {
        for ($hops = 0; $contactId !== null && $hops < 5; $hops++) {
            $contact = Contact::withTrashed()->find($contactId);
            $next = $contact?->getAttribute('merged_into_id');
            if (! is_string($next) || $next === '') {
                return $contact === null || $contact->trashed() ? null : $contact;
            }
            $contactId = $next;
        }

        return null;
    }
}
