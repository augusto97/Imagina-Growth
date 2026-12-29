<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Silence;

use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ChatRating;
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

    /** «¿Te ayudo con algo más?», «¿Tienes otra duda?»: la pregunta de quien ya terminó, sin tildes. */
    private const MORE = '/\b((algo|nada|alguna cosa) mas( (en|que|con|por|para|hoy)\b.*)?$|en que mas\b|mas (dudas?|preguntas?|cosas?)\b|otras? (cosas?|dudas?|preguntas?|inquietud(es)?|consultas?)\b'
        .'|(alguna|tienes|tiene|queda|quedo|hay) (dudas?|preguntas?|inquietud(es)?|consultas?)\b)/';

    /**
     * @param  list<Message>  $in  lo que escribió la persona, del más viejo al más nuevo
     * @param  list<Message>  $out  lo que el negocio le había dicho justo antes; vacío si empezó ella
     */
    public function __construct(public readonly array $in, public readonly array $out) {}

    /** @return list<self> de la más nueva a la más vieja; la primera es la que falta contestar */
    public static function of(Conversation $chat, Message $inbound): array
    {
        $rows = Undelivered::said(Message::query()->where('conversation_id', $chat->id))->where('created_at', '>=', now()->subDays(self::DAYS))
            // «¿Cómo te atendimos?» sale sola al cerrar (0.96.3): un «gracias» después contesta lo que se habló, no la encuesta.
            ->where(fn ($q) => $q->whereNull('idempotency_key')->orWhere('idempotency_key', 'not like', ChatRating::KEY_PREFIX.'%'))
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

    /** ¿Lo último que dijo el negocio salió solo: una campaña, una automatización, la bienvenida (0.96.3)? */
    public function automatic(): bool
    {
        $last = $this->out !== [] ? $this->out[count($this->out) - 1] : null;

        return $last !== null && ! $this->afterAi() && ($last->source_type !== 'inbox' || str_starts_with((string) $last->idempotency_key, AutoReply::KEY_PREFIX));
    }

    /** ¿Lo escribió alguien del equipo (0.96.3)? */
    public function afterPerson(): bool
    {
        return $this->out !== [] && ! $this->afterAi() && ! $this->automatic();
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

    /** Lo único que preguntó el negocio es si se le ofrece algo más (0.96.3): un «no, gracias» no contesta nada pendiente. */
    public function offersMore(): bool
    {
        foreach ($this->out as $m) {
            if (is_array(((array) $m->payload)['interactive'] ?? null)) {
                return false;
            }
        }
        preg_match_all('/[^?¿.!\n]+\?/u', $this->said(), $questions);
        foreach ($questions[0] as $question) {
            if (preg_match(self::MORE, Phrase::fold($question)) !== 1) {
                return false;
            }
        }

        return $questions[0] !== [];
    }

    /** @param  list<Message>  $messages */
    private static function text(array $messages): string
    {
        return trim(implode("\n", array_filter(array_map(fn (Message $m): string => SharedContent::describe((array) $m->payload), $messages))));
    }
}
