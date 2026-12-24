<?php

declare(strict_types=1);

namespace App\Domain\Flows\Says;

use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Jobs\AdvanceFlowRun;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Says\Burst;
use App\Domain\Inbox\Says\Jobs\ReadSaysJob;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\ReadSays;
use App\Domain\Inbox\Says\SaysReads;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;

/**
 * La condición «¿lo dijo el cliente?» de una automatización (0.93.0, docs/diseno/reglas-y-ritmo.md §3).
 *
 * Mira lo que se dijo en el mensaje que empezó el recorrido, con lo que escribió enseguida; si ya pasó tiempo (o no empezó con un mensaje), lo
 * último que escribió esa persona en la última semana. Sin nada escrito es «no».
 *
 * Casi siempre ya está leído. Si se está leyendo en ese momento, espera unos segundos; si nadie había preguntado esa idea, la manda a preguntar.
 * Nunca más de dos minutos: si la IA no contesta, es «no» y el recorrido sigue.
 */
final class SaysCondition
{
    /** Desde hace cuánto cuenta «lo último que escribió». */
    public const LAST_DAYS = 7;

    /** Pasado este tiempo desde que empezó, el mensaje con el que empezó ya no es lo último. */
    private const OWN_MINUTES = 10;

    private const WAIT_SECONDS = 8;

    private const MAX_SECONDS = 120;

    public function __construct(private readonly SaysReads $reads, private readonly ReadSays $read) {}

    /** @return Outcome|array{ok: bool, details: array<string, mixed>} la respuesta, o que toca esperar un momento */
    public function ask(RunState $state, string $phrase): Outcome|array
    {
        $burst = Phrase::fold($phrase) === '' ? null : self::burst($state);
        if ($burst === null) {
            return ['ok' => false, 'details' => ['says' => 'nothing']];
        }
        $workspaceId = $state->run->workspace_id;
        $key = Phrase::key($phrase);
        $answer = $this->reads->answer($workspaceId, $burst, $key);
        if ($state->isTest() && in_array($answer['answer'], [SaysReads::PENDING, SaysReads::UNREAD], true)) {
            // Quien prueba está mirando la pantalla: se pregunta ahí mismo.
            $chat = Conversation::query()->find($burst->newest()->conversation_id);
            if ($chat !== null) {
                $this->read->handle($chat, $burst->newest(), [$phrase]);
            }
            $answer = $this->reads->answer($workspaceId, $burst, $key);
        }
        if ($answer['answer'] === SaysReads::YES) {
            return ['ok' => true, 'details' => ['said' => $answer['place']]];
        }
        if ($answer['answer'] === SaysReads::NO || $state->isTest()) {
            return ['ok' => false, 'details' => $answer['failed'] !== null ? ['says' => 'no_ai', 'ai_reason' => $answer['failed']] : ['says' => 'no']];
        }

        return $this->wait($state, $burst, $phrase, $answer['answer'] === SaysReads::UNREAD);
    }

    /** @return Outcome|array{ok: bool, details: array<string, mixed>} */
    private function wait(RunState $state, Burst $burst, string $phrase, bool $unread): Outcome|array
    {
        $since = $state->stepDetails()['says_since'] ?? null;
        $from = is_string($since) ? CarbonImmutable::parse($since) : $state->now;
        if ($state->now->getTimestamp() - $from->getTimestamp() >= self::MAX_SECONDS) {
            return ['ok' => false, 'details' => ['says' => 'late']];
        }
        // La idea no se había preguntado en estos mensajes: se pregunta una vez, ahora.
        if ($unread && ! is_string($since)) {
            ReadSaysJob::dispatch($state->run->workspace_id, (string) $burst->newest()->conversation_id, $burst->newest()->id, [$phrase]);
        }
        $until = $state->now->addSeconds(self::WAIT_SECONDS);
        AdvanceFlowRun::dispatch($state->run->workspace_id, $state->run->id)->delay($until);

        return Outcome::wait($until, ['says_since' => $from->toIso8601String()]);
    }

    private static function burst(RunState $state): ?Burst
    {
        $run = $state->run;
        $own = $state->now->getTimestamp() - ($run->started_at?->getTimestamp() ?? 0) <= self::OWN_MINUTES * 60 ? self::startedWith($run) : null;

        return $own !== null ? Burst::around($own) : Burst::lastOf($run->contact_id, $state->now->subDays(self::LAST_DAYS));
    }

    /** El mensaje de la persona con el que empezó el recorrido, si empezó con uno. */
    private static function startedWith(FlowRun $run): ?Message
    {
        $id = ((array) (($run->context ?? [])['props'] ?? []))['message_id'] ?? null;
        $message = is_string($id) ? Message::findByPublicId($id) : null;

        return $message !== null && $message->direction === 'in' && $message->contact_id === $run->contact_id && $message->conversation_id !== null ? $message : null;
    }
}
