<?php

declare(strict_types=1);

namespace App\Domain\Cases\Chat;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseMark;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El caso que abrió el agente y que la persona todavía no sabe que tiene (0.93.0, docs/diseno/casos-pqr-ayuda.md §3). El mensaje que se lo cuenta
 * lleva siempre el número, para cuándo le responden y su enlace, aunque la IA no los escriba, y queda anotado como el aviso de ese caso.
 *
 * Mientras nadie se lo diga, su primer paso sigue pendiente: si el proceso se cae o la respuesta no sale, se lo manda el reloj (`igr:cases:tick`).
 */
final class OpenedCase
{
    private function __construct(
        public readonly string $eventId,
        public readonly int $number,
        public readonly string $day,
        public readonly string $url,
        public readonly string $text,
    ) {}

    public static function of(Workspace $ws, SupportCase $case): ?self
    {
        $event = SupportCaseEvent::query()->where('case_id', $case->id)->where('kind', 'opened')->orderBy('id')->first();

        return $event !== null ? self::from($ws, $case, $event) : null;
    }

    /** Por el paso con el que se abrió (`ActionOutcome::$left['case']`). */
    public static function find(Workspace $ws, string $eventId): ?self
    {
        $event = SupportCaseEvent::query()->where('kind', 'opened')->find($eventId);
        $case = $event !== null ? SupportCase::query()->find($event->case_id) : null;

        return $event !== null && $case !== null ? self::from($ws, $case, $event) : null;
    }

    /** El que abrió en este chat y nadie le ha contado: la respuesta que venía con el número no salió (escribió otra vez, se cortó). */
    public static function untold(Workspace $ws, Conversation $chat, ?Contact $contact): ?self
    {
        if ($contact === null || CaseMark::of($contact) === CaseMark::NONE) {
            return null;
        }
        $case = SupportCase::query()->where('conversation_id', $chat->id)->where('created_via', 'agent')->where('created_at', '>=', now()->subDay())->orderByDesc('id')->first();
        $event = $case !== null ? SupportCaseEvent::query()->where('case_id', $case->id)->where('kind', 'opened')->orderBy('id')->first() : null;

        return $case !== null && $event !== null && $event->sent_by === SupportCaseEvent::PENDING && ($event->data['said'] ?? false) === true ? self::from($ws, $case, $event) : null;
    }

    private static function from(Workspace $ws, SupportCase $case, SupportCaseEvent $event): self
    {
        return new self($event->id, $case->number, CaseTexts::day($ws, $case->due_at), CaseLink::url($ws, $case), CaseTexts::message($ws, $case, $event));
    }

    /** El mensaje con lo que le falte de lo que tiene que saber. */
    public function told(string $reply): string
    {
        $has = str_contains($reply, $this->url);
        if (! $this->names($reply)) {
            return trim(rtrim($reply)."\n\n".($has ? __('Es tu caso :number.', ['number' => $this->number]) : $this->text));
        }
        $rest = trim((mb_stripos($reply, $this->day) === false ? __('Te respondemos a más tardar el :day.', ['day' => $this->day]).' ' : '').($has ? '' : __('Aquí ves en qué va:').' '.$this->url));

        return $rest === '' ? $reply : rtrim($reply)."\n\n".$rest;
    }

    /** Ya salió: ese mensaje es el aviso del caso. Si alguien lo mandó antes, queda el primero. */
    public function sent(string $messageId): void
    {
        $event = SupportCaseEvent::query()->find($this->eventId);
        if ($event?->sent_by === SupportCaseEvent::PENDING) {
            $event->sentVia('chat', $messageId);
        }
    }

    /** ¿Ese texto se lo cuenta? */
    public function isIn(string $text): bool
    {
        return str_contains($text, $this->url) || $this->names($text);
    }

    /** ¿Dice el número? «1042» o «1.042». */
    private function names(string $reply): bool
    {
        return preg_match('/(?<!\d|\d[.,])(?:'.$this->number.'|'.preg_quote(number_format($this->number, 0, ',', '.'), '/').')(?!\d|[.,]\d)/', str_replace($this->url, '', $reply)) === 1;
    }
}
