<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Trials;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Says\SaidText;
use App\Domain\Intelligence\Ai\Copilot\Http\CopilotController;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * Lo que se ve de una prueba (0.93.0): por dónde va, los mensajes en los que habría dicho que sí con la frase marcada y unos en los que no. El texto
 * se lee del chat en ese momento: si borraron el mensaje, no sale.
 */
final class TrialView
{
    private const YES = 20;

    private const NO = 6;

    /** Letras que se muestran a cada lado de la frase. */
    private const AROUND = 110;

    /** @return array<string, mixed> */
    public static function of(Trial $trial): array
    {
        $yes = array_slice($trial->yes, 0, self::YES);
        $no = array_slice($trial->no, 0, self::NO);
        $messages = Message::query()->whereIn('id', [...array_column($yes, 0), ...$no])->get()->keyBy('id');
        $chats = Conversation::query()->whereIn('id', $messages->pluck('conversation_id')->unique())->get(['id', 'workspace_id', 'contact_id'])->keyBy('id');
        $people = Contact::query()->whereIn('id', $chats->pluck('contact_id')->unique())->get()->keyBy('id');
        $row = function (string $id, ?int $at, ?int $length) use ($messages, $chats, $people): ?array {
            $message = $messages->get($id);
            $chat = $chats->get((string) $message?->conversation_id);
            $contact = $people->get((string) $chat?->contact_id);
            $text = $message !== null ? SaidText::of($message) : '';

            return $message === null || $chat === null || $contact === null || $text === '' ? null : [
                'id' => $message->publicId(), 'conversation' => $chat->publicId(), 'name' => InboxQuery::name($contact), 'at' => $message->created_at?->toIso8601String(), 'kind' => SaidText::kind($message),
            ] + self::cut($text, $at, $length);
        };

        return [
            'id' => $trial->id,
            'phrase' => $trial->phrase,
            'status' => $trial->status,
            'days' => TrialSample::DAYS,
            'found' => $trial->found,
            'total' => $trial->total,
            'read' => $trial->read,
            'yes_count' => count($trial->yes),
            'yes' => array_values(array_filter(array_map(fn (array $p): ?array => $row($p[0], $p[1], $p[2]), $yes))),
            'no' => array_values(array_filter(array_map(fn (string $id): ?array => $row($id, null, null), $no))),
            'error' => $trial->failed === null ? null : self::why($trial->failed),
        ];
    }

    /** @return array{before: string, mark: string, after: string} */
    private static function cut(string $text, ?int $at, ?int $length): array
    {
        $flat = fn (string $s): string => (string) preg_replace('/\s+/u', ' ', $s);
        if ($at === null || $length === null || $at >= mb_strlen($text)) {
            $all = trim($flat($text));

            return ['before' => mb_strlen($all) > 2 * self::AROUND ? mb_substr($all, 0, 2 * self::AROUND).'…' : $all, 'mark' => '', 'after' => ''];
        }
        $before = $flat(mb_substr($text, 0, $at));
        $after = $flat(mb_substr($text, $at + $length));

        return [
            'before' => ltrim(mb_strlen($before) > self::AROUND ? '…'.mb_substr($before, -self::AROUND) : $before),
            'mark' => $flat(mb_substr($text, $at, $length)),
            'after' => rtrim(mb_strlen($after) > self::AROUND ? mb_substr($after, 0, self::AROUND).'…' : $after),
        ];
    }

    private static function why(string $reason): string
    {
        return match ($reason) {
            'disabled', 'own_key', 'own_models', 'own_error', 'plan' => (string) __('La IA no está activa en este negocio.'),
            default => CopilotController::unavailableMessage(new AiUnavailable($reason)),
        };
    }
}
