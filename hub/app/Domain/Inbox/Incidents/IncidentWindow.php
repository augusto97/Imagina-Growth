<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Says\ReadableChats;
use App\Domain\Inbox\Says\SaidText;
use App\Domain\Inbox\Says\Worth;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Quiénes escribieron en una hora y de qué hablan (0.93.0). Lee los mensajes, saca las palabras y no guarda nada más. Con el negocio como contexto.
 */
final class IncidentWindow
{
    public const MINUTES = 60;

    /** Los que se leen de una hora. En una más llena, los más recientes: la muestra alcanza de sobra para ver que se repite. */
    private const MESSAGES = 3000;

    /** Quien recibió algo del negocio o llegó de un anuncio hace menos de esto escribe por eso. */
    private const INVITED_HOURS = 48;

    /** Lo que el negocio manda sin que le hayan escrito. También cuenta lo que se le mandó a varios chats a la vez. */
    private const WROTE_FIRST = ['campaign', 'flow', 'loyalty', 'referral', 'wallet'];

    /** Un texto largo igual, letra por letra, en varias personas es el de un enlace o un código QR: lo escribió el negocio. */
    private const SAME_TEXT_PEOPLE = 3;

    private const SAME_TEXT_WORDS = 5;

    /** @return array<string, Writer> por contacto: los de la última hora, sabiendo a quién le escribió antes el negocio */
    public function now(CarbonImmutable $now): array
    {
        $writers = $this->read($now->subMinutes(self::MINUTES), $now, true);
        $this->markInvited($writers, $now);

        return $writers;
    }

    /** @return array<string, Writer> los de otra hora, para comparar: aquí cuentan todos, así lo normal nunca queda corto */
    public function before(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->read($from, $to, false);
    }

    /** @return array<string, Writer> */
    private function read(CarbonImmutable $from, CarbonImmutable $to, bool $withoutTemplates): array
    {
        $messages = Message::query()->where('direction', 'in')->where('created_at', '>', $from)->where('created_at', '<=', $to)->whereNotNull('conversation_id')
            ->orderByDesc('created_at')->limit(self::MESSAGES)->get(['id', 'workspace_id', 'conversation_id', 'direction', 'payload', 'created_at'])->reverse();
        $contacts = ReadableChats::among(array_values(array_unique(array_map(strval(...), $messages->pluck('conversation_id')->all()))));
        $texts = [];
        foreach ($messages as $message) {
            $text = isset($contacts[(string) $message->conversation_id]) ? SaidText::of($message) : '';
            if (Worth::says($text)) {
                $texts[$message->id] = $text;
            }
        }
        $written = $withoutTemplates ? self::templates($messages, $texts, $contacts) : [];
        $writers = [];
        foreach ($messages as $message) {
            $text = $texts[$message->id] ?? null;
            if ($text === null) {
                continue;
            }
            $words = IncidentWords::of($text);
            if (isset($written[$text]) && ! in_array(IncidentWords::FAILS, $words, true)) {
                continue;
            }
            $contact = $contacts[(string) $message->conversation_id];
            $at = $message->created_at?->getTimestamp() ?? 0;
            $writer = $writers[$contact] ??= new Writer($contact, [], first: $at);
            $writer->words = array_values(array_unique([...$writer->words, ...$words]));
            $writer->chats[(string) $message->conversation_id] = $at;
            $writer->messages[] = $message->id;
        }

        return $writers;
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @param  array<string, string>  $texts
     * @param  array<string, string>  $contacts
     * @return array<string, true>
     */
    private static function templates(Collection $messages, array $texts, array $contacts): array
    {
        $people = [];
        foreach ($messages as $message) {
            $text = $texts[$message->id] ?? null;
            if ($text !== null && preg_match_all('/[\p{L}\p{N}]+/u', $text) >= self::SAME_TEXT_WORDS) {
                $people[$text][$contacts[(string) $message->conversation_id]] = true;
            }
        }

        return array_map(fn (): bool => true, array_filter($people, fn (array $who): bool => count($who) >= self::SAME_TEXT_PEOPLE));
    }

    /**
     * A quiénes invitó el negocio a escribir y con qué campaña.
     *
     * @param  array<string, Writer>  $writers
     */
    private function markInvited(array $writers, CarbonImmutable $now): void
    {
        $since = $now->subHours(self::INVITED_HOURS);
        foreach (array_chunk(array_map(strval(...), array_keys($writers)), 500) as $ids) {
            $sent = Message::query()->whereIn('contact_id', $ids)->where('direction', 'out')->where('created_at', '>=', $since)
                ->where(fn ($q) => $q->where('kind', MessageKind::Marketing->value)->orWhereIn('source_type', self::WROTE_FIRST)->orWhere('idempotency_key', 'like', 'inbox:%:bulk-%'))
                ->orderBy('created_at')->toBase()->get(['contact_id', 'campaign_id']);
            foreach ($sent as $row) {
                $writer = $writers[(string) $row->contact_id];
                $writer->invited = true;
                $writer->campaign = is_string($row->campaign_id) ? $row->campaign_id : $writer->campaign;
            }
        }
        $chats = array_merge([], ...array_values(array_map(fn (Writer $w): array => array_map(strval(...), array_keys($w->chats)), $writers)));
        foreach (array_chunk($chats, 500) as $ids) {
            foreach (Conversation::query()->whereIn('id', $ids)->where('ad_entry_at', '>=', $since)->pluck('contact_id') as $contact) {
                if (isset($writers[(string) $contact])) {
                    $writers[(string) $contact]->invited = true;
                }
            }
        }
    }
}
