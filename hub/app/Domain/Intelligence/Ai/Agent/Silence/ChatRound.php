<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Silence;

use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;

/**
 * Una ida y vuelta del chat (0.96.2): lo que dijo el negocio y lo que la persona contestó a eso, todo junto si fueron varios mensajes seguidos.
 */
final class ChatRound
{
    /** Hasta dónde se mira: lo de hace más de una semana es otra conversación. */
    private const DAYS = 7;

    private const MESSAGES = 60;

    /**
     * @param  list<Message>  $in  lo que escribió la persona, del más viejo al más nuevo
     * @param  list<Message>  $out  lo que el negocio le había dicho justo antes; vacío si empezó ella
     */
    public function __construct(public readonly array $in, public readonly array $out) {}

    /** @return list<self> de la más nueva a la más vieja; la primera es la que falta contestar */
    public static function of(Conversation $chat, Message $inbound): array
    {
        $rows = Undelivered::said(Message::query()->where('conversation_id', $chat->id))->where('created_at', '>=', now()->subDays(self::DAYS))
            ->where(fn ($q) => $q->where('created_at', '<', $inbound->created_at)->orWhere(fn ($w) => $w->where('created_at', $inbound->created_at)->where('id', '<=', $inbound->id)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MESSAGES)->get();
        [$rounds, $in, $out] = [[], [], []];
        foreach ($rows as $m) {
            if ($m->direction === 'in' && $out !== []) {
                $rounds[] = new self($in, $out);
                [$in, $out] = [[], []];
            }
            if ($m->direction === 'in') {
                array_unshift($in, $m);
            } elseif ($in !== []) {
                array_unshift($out, $m);
            }
        }

        return $in === [] ? $rounds : [...$rounds, new self($in, $out)];
    }

    /** Lo que dijo el negocio, en un solo texto. */
    public function said(): string
    {
        return self::text($this->out);
    }

    /** Lo que contestó la persona, en un solo texto. */
    public function answered(): string
    {
        return self::text($this->in);
    }

    /** ¿Lo último que dijo el negocio lo escribió la IA? */
    public function afterAi(): bool
    {
        return $this->out !== [] && str_starts_with((string) $this->out[count($this->out) - 1]->idempotency_key, 'agent:');
    }

    /** Segundos entre lo último que dijo el negocio y lo primero que contestó la persona; null si empezó ella. */
    public function seconds(): ?int
    {
        $last = $this->out !== [] ? $this->out[count($this->out) - 1] : null;
        $from = $last !== null ? ($last->sent_at ?? $last->created_at) : null;

        return $from === null || $this->in[0]->created_at === null ? null : max(0, (int) $from->diffInSeconds($this->in[0]->created_at, false));
    }

    /** ¿Lo que dijo el negocio espera una respuesta? Una pregunta o unas opciones para tocar. */
    public function asked(): bool
    {
        foreach ($this->out as $m) {
            if (is_array(((array) $m->payload)['interactive'] ?? null)) {
                return true;
            }
        }

        return str_contains($this->said(), '?');
    }

    /** @param  list<Message>  $messages */
    private static function text(array $messages): string
    {
        return trim(implode("\n", array_filter(array_map(fn (Message $m): string => SharedContent::describe((array) $m->payload), $messages))));
    }
}
