<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Support\Phone\Phone;

/**
 * De quién es un chat y qué fue lo último que escribió, en una línea (0.77.0): lo que dicen los avisos del equipo para no
 * entrar a ciegas. Solo mira los mensajes del cliente: una nota interna o una respuesta del equipo nunca sale aquí. Corre
 * con el espacio de trabajo activo.
 */
final class ChatPreview
{
    /** El nombre de la persona para el título de un aviso; sin nombre, el teléfono enmascarado o el canal (como la lista). */
    public static function name(Conversation $chat): string
    {
        return self::who($chat, false);
    }

    /** @param bool $fullPhone quien puede ver los datos de contacto lee el teléfono completo si la persona no tiene nombre */
    public static function who(Conversation $chat, bool $fullPhone): string
    {
        $contact = Contact::query()->find($chat->contact_id);
        if ($contact === null) {
            return __('Sin nombre');
        }
        $unnamed = trim(((string) $contact->first_name).((string) $contact->last_name)) === '';

        return $unnamed && $fullPhone && is_string($contact->phone) ? Phone::display($contact->phone)
            : PushMessage::clip(InboxQuery::name($contact, self::account($chat)?->channel), 60);
    }

    /** Por dónde escribió, si el negocio atiende por más de un canal o número: «Instagram» o el nombre del número. */
    public static function channel(Conversation $chat): ?string
    {
        $accounts = ChannelAccount::query()->notRemoved()->get(['id', 'channel', 'display_name'])->filter(fn (ChannelAccount $a) => $a->channel->isConversational());
        $mine = $accounts->firstWhere('id', $chat->channel_account_id);
        if ($mine === null || $accounts->count() < 2) {
            return null;
        }
        $name = trim((string) $mine->display_name);

        return $accounts->where('channel', $mine->channel)->count() > 1 && $name !== '' ? PushMessage::clip($name, 30) : mb_ucfirst($mine->channel->label());
    }

    /** El último mensaje del cliente en el chat. */
    public static function last(Conversation $chat): ?Message
    {
        return Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->orderByDesc('id')->first();
    }

    /** El comienzo de lo último que escribió el cliente; null si el chat no tiene mensajes suyos. */
    public static function lastLine(Conversation $chat): ?string
    {
        $last = self::last($chat);

        return $last !== null ? self::line((array) $last->payload) : null;
    }

    /**
     * Un mensaje del cliente en una línea, como la muestra WhatsApp: su texto o qué mandó («Foto: así quedó», «Nota de voz:
     * hola, quería saber…», «Documento: cotización.pdf»).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function line(array $payload): string
    {
        $text = self::text($payload['text'] ?? null);
        $type = self::text($payload['type'] ?? null);
        // El archivo que el equipo borró (0.88.0): lo que escribió o, si no hay nada, que ya no está.
        if (($erased = ErasedFile::of($payload)) !== null) {
            return PushMessage::clip($text !== '' ? $text : __('Mandó :what que el equipo borró', ['what' => ErasedFile::what($erased['what'])]), PushMessage::QUOTE_MAX);
        }
        [$what, $detail] = match ($type) {
            'image' => [__('Foto'), $text],
            'video' => [__('Video'), $text],
            'sticker' => [__('Sticker'), ''],
            'audio' => [__('Nota de voz'), SharedContent::heard($payload) ?? $text],
            'document' => [__('Documento'), self::document($payload, $text)],
            'location' => [__('Ubicación'), self::text($payload['location']['name'] ?? null) ?: self::text($payload['location']['address'] ?? null)],
            'contacts' => [__('Contacto'), implode(', ', array_filter(array_map(fn ($c) => is_array($c) ? self::text($c['name'] ?? null) : '', (array) ($payload['contacts'] ?? []))))],
            'order' => [__('Pedido'), implode(' · ', array_filter([$text, is_array($payload['order'] ?? null) ? SharedContent::orderLine($payload['order']) : '']))],
            'story_reply' => [__('Respondió a tu historia'), $text],
            'story_mention' => [__('Te mencionó en su historia'), $text],
            'share' => [__('Compartió una publicación'), $text],
            'ephemeral' => [__('Foto o video temporal'), ''],
            default => [$text !== '' ? $text : __('Mensaje que solo se ve en la app'), ''],
        };

        return PushMessage::clip($detail !== '' ? $what.': '.$detail : $what, PushMessage::QUOTE_MAX);
    }

    /** @param array<string, mixed> $payload */
    private static function document(array $payload, string $caption): string
    {
        $name = self::text($payload['media']['filename'] ?? null);

        // WhatsApp suele repetir el nombre del archivo como pie.
        return implode(' · ', array_filter([$name, $caption !== $name ? $caption : ''], fn (string $v) => $v !== ''));
    }

    private static function account(Conversation $chat): ?ChannelAccount
    {
        return ChannelAccount::query()->find($chat->channel_account_id);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
