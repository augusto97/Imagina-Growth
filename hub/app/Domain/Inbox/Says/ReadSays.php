<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Says\Events\SaysRead;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\DB;

/**
 * Lee lo que acaba de escribir una persona y guarda qué ideas del negocio dijo (0.93.0, docs/diseno/reglas-y-ritmo.md §3). Un mensaje se pregunta una
 * vez: con lo que ya se preguntó no se vuelve a llamar a la IA aunque el trabajo se repita. Al terminar avisa (`SaysRead`), también si la IA no
 * contestó: nada se queda esperando.
 */
final class ReadSays
{
    /** Ya quedó leído (o no había nada que leer). */
    public const DONE = 'done';

    /** Falta escuchar la nota de voz o ver la foto: hay que volver en unos segundos. */
    public const WAITING = 'waiting';

    /** La IA falló un momento: se puede intentar otra vez. */
    public const FAILED = 'failed';

    /** Lo que se dijo hace más que esto ya no empieza nada: llegaría tarde. */
    private const STALE_MINUTES = 120;

    public function __construct(private readonly PhraseList $phrases, private readonly AskSays $ask, private readonly AiAvailability $ai) {}

    /**
     * @param  list<string>  $extra  frases que alguien necesita saber aunque no estén en uso (la prueba de una automatización)
     * @param  bool  $wait  puede esperar lo que todavía se está escuchando
     * @param  bool  $retry  si la IA falla un momento, se puede volver a intentar; si no, es «no»
     */
    public function handle(Conversation $conversation, Message $message, array $extra = [], bool $wait = false, bool $retry = false): string
    {
        $workspaceId = $conversation->workspace_id;
        $contact = Contact::query()->find($conversation->contact_id);
        if ($contact === null || $conversation->isBlocked() || ! ContactRelationship::contactAiReplies($contact)) {
            return self::DONE;
        }
        $burst = Burst::around($message);
        if ($wait && $burst->waiting()) {
            return self::WAITING;
        }
        $key = $burst->key();
        if ($key === null) {
            return self::DONE;
        }
        $used = $this->phrases->inUse($workspaceId);
        $phrases = $used;
        foreach ($extra as $phrase) {
            $phrases[Phrase::key($phrase)] ??= $phrase;
        }
        $rows = SaysReads::rows($workspaceId, $burst->ids());
        $read = $rows[$key] ?? null;
        // Lo que no se alcanzó a preguntar (la IA falló) no está en `asked`: se vuelve a intentar; lo demás, no.
        $missing = array_diff_key($phrases, array_flip($read['asked'] ?? []));
        if ($missing === []) {
            return self::DONE;
        }
        $said = [];
        $failed = null;
        $reason = $this->ai->blocked($workspaceId) ? (string) $this->ai->reason($workspaceId) : null;
        if ($reason !== null) {
            $failed = $reason;
        } else {
            try {
                $said = AiDeadline::within(AskSays::SECONDS, fn (): array => $this->ask->handle($workspaceId, $burst, $missing, $contact));
            } catch (AiUnavailable $e) {
                if ($retry && $e->passing()) {
                    return self::FAILED;
                }
                $failed = $e->reason;
            }
        }
        self::save($workspaceId, $key, array_map(strval(...), array_keys($missing)), $said, $failed);

        // Lo que ya había dicho en estos mismos mensajes seguidos no vuelve a contar: «quiero mi plata», «sí, que me la devuelvan».
        $before = [];
        foreach ($rows as $row) {
            $before += $row['said'];
        }
        $new = array_diff_key($said, $before);
        if ($new !== []) {
            // Es solo la cuenta de aciertos: si falla, lo que empieza con esto empieza igual.
            rescue(fn () => DB::table('message_conditions')->where('workspace_id', $workspaceId)->whereIn('phrase_key', array_map(strval(...), array_keys($new)))
                ->update(['hits' => DB::raw('hits + 1'), 'last_hit_at' => now(), 'updated_at' => now()]));
        }
        if ($used !== [] && $burst->newest()->created_at?->greaterThan(now()->subMinutes(self::STALE_MINUTES)) === true) {
            event(new SaysRead($workspaceId, $conversation->id, (string) $conversation->contact_id, $key, array_intersect_key($new, $used)));
        }

        return self::DONE;
    }

    /**
     * @param  list<string>  $asked
     * @param  array<string, array{0: string, 1: int, 2: int}>  $said
     */
    private static function save(string $workspaceId, string $messageId, array $asked, array $said, ?string $failed): void
    {
        DB::transaction(function () use ($workspaceId, $messageId, $asked, $said, $failed): void {
            $row = DB::table('message_condition_reads')->where('message_id', $messageId)->lockForUpdate()->first();
            $before = $row === null ? ['asked' => [], 'said' => []] : ['asked' => (array) json_decode((string) $row->asked, true), 'said' => (array) json_decode((string) $row->said, true)];
            DB::table('message_condition_reads')->upsert([[
                'message_id' => $messageId, 'workspace_id' => $workspaceId,
                'asked' => (string) json_encode(array_values(array_unique([...$before['asked'], ...($failed === null ? $asked : [])]))),
                'said' => (string) json_encode((object) ($said + $before['said'])),
                'failed' => $failed === null ? null : mb_substr($failed, 0, 24), 'created_at' => $row->created_at ?? now(),
            ]], ['message_id'], ['asked', 'said', 'failed']);
        });
    }
}
