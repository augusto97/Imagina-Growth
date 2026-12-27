<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Collection;

/**
 * ¿Quién escribe en un chat de correo es la persona del chat? (0.96.0, docs/diseno/correo-que-entra.md §4.3). Cualquiera puede poner la dirección de
 * otro como remitente, así que hace falta la firma de su dominio (`InboundEmail::proven`). Lo pregunta `ChatIdentity::of`, y con eso todas las
 * herramientas del agente.
 *
 * Está comprobado si lo está **todo** lo que falta por contestar y nada de lo que la IA va a leer del hilo dice ser de esa persona sin
 * comprobarlo: si no, uno falso podría dejar escrito lo que el siguiente, verdadero, parecería confirmar. Quien estaba copiado en el correo es
 * quien dice, pero no es la persona del chat: con lo suyo por contestar, tampoco.
 */
final class MailIdentity
{
    /** Los mensajes del hilo que se miran: al menos los que lee la IA (`SalesAgent::HISTORY`). */
    public const LOOK_BACK = 30;

    public static function proven(Conversation $chat): bool
    {
        $rows = Message::query()->where('conversation_id', $chat->id)->orderByDesc('id')->limit(self::LOOK_BACK)->get();
        $theirs = $rows->filter(fn (Message $m): bool => $m->direction === 'in');
        $answered = $rows->first(fn (Message $m): bool => $m->direction === 'out' && ! in_array($m->status, Undelivered::STATUSES, true));
        $waiting = $theirs->filter(fn (Message $m): bool => $answered === null || $m->id > $answered->id);
        $now = $waiting->isNotEmpty() ? $waiting : $theirs->take(1);

        return $now->isNotEmpty() && ! $now->contains(self::byGuest(...)) && self::allProven($theirs->reject(self::byGuest(...)));
    }

    /**
     * ¿Ese mensaje alcanza para decidir algo por la persona («sí, cancélala», «la 2»)? En un correo, solo el que comprobó de quién es; en lo demás,
     * siempre.
     */
    public static function mayDecide(Message $message): bool
    {
        return $message->channel !== Channel::Email || InboundEmail::provenFor($message);
    }

    /** ¿Lo escribió alguien que estaba copiado y no la persona del chat? (`MailThread::joined`) */
    public static function byGuest(Message $message): bool
    {
        return (((array) $message->payload)['mail']['guest'] ?? false) === true;
    }

    /** ¿La ficha nació con ese chat? Entonces no hay nada de nadie que cuidar: lo único que se sabe de ella es lo que escribió ahí. */
    public static function bornHere(Contact $contact, Conversation $chat): bool
    {
        return $contact->created_at !== null && $chat->created_at !== null && $contact->created_at->greaterThanOrEqualTo($chat->created_at->copy()->subMinutes(5))
            && ! Conversation::query()->where('contact_id', $contact->id)->whereKeyNot($chat->id)->exists();
    }

    /**
     * Lo que sirve para llenar la ficha o la memoria de la persona con lo que dijo: ni lo de quien estaba copiado ni, si ya la conocíamos, lo que no
     * comprobó que lo escribió ella. En lo demás que no es correo, todo.
     *
     * @param  Collection<int, Message>  $rows
     * @return Collection<int, Message>
     */
    public static function theirs(Conversation $chat, Collection $rows): Collection
    {
        if (! $chat->isMail()) {
            return $rows;
        }
        $contact = $chat->contact_id !== null ? Contact::query()->find($chat->contact_id) : null;
        $new = $contact !== null && self::bornHere($contact, $chat);

        return $rows->filter(fn (Message $m): bool => $m->direction !== 'in' || (! self::byGuest($m) && ($new || InboundEmail::provenFor($m))))->values();
    }

    /** @param Collection<int, Message> $messages */
    private static function allProven(Collection $messages): bool
    {
        if ($messages->isEmpty()) {
            return false;
        }
        $emails = InboundEmail::query()->whereIn('message_id', $messages->pluck('id'))->get()->keyBy('message_id');

        return $messages->every(fn (Message $m): bool => InboundEmail::wroteBy($emails->get($m->id) ?? InboundEmail::of($m), $m));
    }
}
