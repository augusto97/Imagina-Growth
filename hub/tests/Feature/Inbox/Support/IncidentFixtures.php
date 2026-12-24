<?php

namespace Tests\Feature\Inbox\Support;

use App\Domain\Inbox\Incidents\AskIncidentName;
use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Inbox\Incidents\ReviewIncidents;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use Illuminate\Support\Facades\DB;

/** Un negocio al que le escriben muchos por lo mismo (0.93.0, docs/diseno/reglas-y-ritmo.md §4). */
trait IncidentFixtures
{
    use SaysFixtures;

    public const COUPON = [
        'Hola, el cupón NAVIDAD no funciona', 'no me deja poner el cupon navidad', 'Me sale error con el código NAVIDAD', 'el descuento no se aplica, puse navidad',
        'no me sirve el cupón', 'Buenas tardes, estoy intentando comprar y el cupón navidad me dice que es inválido',
    ];

    public const SHIPPING = ['no me ha llegado el pedido', 'mi envío no llega y ya pasaron 8 días', 'mi pedido no ha llegado', 'nunca me llegó el paquete'];

    public const HOURS = ['¿a qué hora abren hoy?', 'Hola, a qué hora abren', 'buenas, ¿hasta qué hora abren?', '¿hoy abren? ¿a qué hora?'];

    /**
     * Estas personas escriben, cada una por su lado, uno por minuto hasta ahora.
     *
     * @param  list<string>  $ways
     * @param  array<string, mixed>  $attrs
     * @return list<Conversation>
     */
    public function peopleSay(int $count, array $ways, int $minutesAgo = 5, array $attrs = []): array
    {
        $chats = [];
        for ($i = 0; $i < $count; $i++) {
            $at = now()->subMinutes($minutesAgo)->subSeconds(20 * ($count - $i));
            $chats[] = $chat = $this->chatWith('Persona '.$i, ['last_inbound_at' => $at, 'last_message_at' => $at, 'awaiting_since' => $at] + $attrs);
            $this->writeAt($chat, $ways[$i % count($ways)], $at);
        }

        return $chats;
    }

    public function writeAt(Conversation $chat, string $text, mixed $at, string $direction = 'in', array $extra = []): Message
    {
        $message = $direction === 'in' ? $this->says($chat, $text, [], false) : $this->answers($chat, $text);
        DB::table('messages')->where('id', $message->id)->update(['created_at' => $at, 'queued_at' => $at] + $extra);
        if ($direction === 'in') {
            DB::table('conversations')->where('id', $chat->id)->update(['last_inbound_at' => $at]);
        }

        return $message->refresh();
    }

    /** Lo de siempre: escribe esta gente a esta hora los últimos siete días y este día las últimas semanas. */
    public function usually(int $count, array $ways): void
    {
        foreach ([1, 2, 3, 4, 5, 6, 7, 14, 21, 28] as $days) {
            for ($i = 0; $i < $count; $i++) {
                $this->writeAt($this->chatWith('Antes '.$days.' '.$i), $ways[$i % count($ways)], now()->subDays($days)->subMinutes(10 + $i));
            }
        }
    }

    public function review(): void
    {
        ($this->in)(fn () => app(ReviewIncidents::class)->handle($this->ws->refresh()));
    }

    public function aiNames(string $name): void
    {
        $this->ai->replyJson(['nombre' => $name]);
    }

    /** @return list<ChatIncident> */
    public function incidents(): array
    {
        return ($this->in)(fn (): array => ChatIncident::query()->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /** @return list<array{0: string, 1: string, 2: string}> a quién, el título y lo que dice, en orden */
    public function told(string $kind = 'conversation.incident'): array
    {
        return ($this->in)(fn (): array => Notice::query()->where('kind', $kind)->orderBy('id')->get()->map(fn (Notice $n): array => [(string) $n->user_id, (string) $n->title, (string) $n->body])->all());
    }

    /** @return list<string> lo que se le pidió nombrar a la IA, una entrada por llamada */
    public function named(): array
    {
        return array_values(array_map(fn (array $r): string => (string) $r['request']->messages[0]['content'],
            array_filter($this->ai->requests, fn (array $r): bool => $r['request']->feature === AskIncidentName::FEATURE)));
    }
}
