<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Actions\DecideApproval;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Lo que ve el equipo de las preguntas de la IA (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): la marca en la lista, la tarjeta
 * del chat y las líneas de su historia. Los textos van cifrados en `ai_team_questions`: ni los eventos ni los turnos los repiten.
 *
 * Tres estados: `asks` (la IA espera que alguien conteste), `telling` (ya contestaron y la IA se lo está diciendo al cliente) y
 * `ready` (ya contestaron y le toca enviárselo a una persona; `reason` dice por qué no lo hizo la IA). Lo que pide permiso para hacer
 * (0.90.0) pasa además por `doing`: alguien lo autorizó y se está haciendo.
 */
final class TeamQuestionCards
{
    /**
     * La marca de cada chat de la lista, en una consulta: cuántas esperan respuesta y hasta cuándo la primera, o que hay una lista
     * para enviar.
     *
     * @param  array<int, mixed>  $conversationIds
     * @return array<string, array{state: 'asks'|'ready', count: int, due_at: string|null, kind?: 'approval'}> `kind`: la primera pide permiso (0.90.0)
     */
    public static function marks(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $out = [];
        foreach (TeamQuestion::query()->whereIn('conversation_id', $conversationIds)->where(TeamQuestions::open(...))->orderBy('due_at')
            ->get(['id', 'conversation_id', 'kind', 'status', 'outcome', 'due_at']) as $q) {
            $state = self::state($q);
            $mark = $out[$q->conversation_id] ?? null;
            if ($state === 'asks') {
                $out[$q->conversation_id] = ['state' => 'asks', 'count' => ($mark !== null && $mark['state'] === 'asks' ? $mark['count'] : 0) + 1,
                    'due_at' => $mark['due_at'] ?? $q->due_at?->toIso8601String()]
                    + (($mark !== null && $mark['state'] === 'asks' ? isset($mark['kind']) : $q->isApproval()) ? ['kind' => 'approval'] : []);
            } elseif ($state === 'ready' && $mark === null) {
                $out[$q->conversation_id] = ['state' => 'ready', 'count' => 1, 'due_at' => null];
            }
        }

        return $out;
    }

    /** @return list<TeamQuestion> las del chat que todavía piden algo, la más antigua primero */
    public static function open(string $conversationId): array
    {
        return array_values(TeamQuestion::query()->where('conversation_id', $conversationId)->where(TeamQuestions::open(...))->orderBy('id')->limit(10)->get()->all());
    }

    /** Lo que espera respuesta en el chat, lo más antiguo: el texto del aviso con la app abierta. */
    public static function asking(string $conversationId): ?TeamQuestion
    {
        return TeamQuestion::query()->where('conversation_id', $conversationId)->where('status', 'pending')->orderBy('id')->first();
    }

    /**
     * @param  array<string, string>  $names  quién es cada persona del equipo
     * @param  Conversation|null  $conversation  el chat de la pregunta: lo que quiere hacer se revisa como está ahí
     * @return array<string, mixed>
     */
    public static function card(TeamQuestion $q, array $names, ?Conversation $conversation = null): array
    {
        $state = self::state($q);

        return [
            'id' => $q->publicId(), 'state' => $state, 'question' => $q->question, 'context' => $q->context, 'options' => array_values((array) ($q->options ?? [])),
            // Viene marcado «Que lo recuerde para otros clientes»: el modelo dijo que sirve otro día.
            'remember' => $q->reusable,
            'asked_at' => $q->created_at?->toIso8601String(), 'due_at' => $state === 'asks' ? $q->due_at?->toIso8601String() : null,
            'answer' => $q->answer, 'answered_by' => $q->answered_by !== null ? ($names[$q->answered_by] ?? null) : null,
            'reason' => $state === 'ready' ? $q->outcome_reason : null,
            // `saved`: ya lo sabe para otros clientes; `proposed`: queda por aprobar; null: no se guardó.
            'learned' => $q->learned,
        ] + ($q->isApproval() ? ['kind' => 'approval', 'approval' => self::approval($q, $conversation)] : []);
    }

    /**
     * Lo que quiere hacer (0.90.0), con lo que necesita quien lo decide: los datos, qué pasó la última vez que se intentó, por qué ya no
     * se puede y si el cliente escribió después de que la IA lo pidió.
     *
     * @return array<string, mixed>
     */
    private static function approval(TeamQuestion $q, ?Conversation $conversation): array
    {
        $proposal = (array) $q->proposal;
        $waits = $q->status === 'pending';
        [$wrote, $said] = $waits ? DecideApproval::wroteAfter($q) : [null, ''];
        $card = ProposedAction::card($proposal, $conversation);

        return [
            'name' => (string) ($proposal['name'] ?? ''), 'system' => (string) ($proposal['system'] ?? ''), 'fields' => array_values((array) ($proposal['fields'] ?? [])),
            'changed' => array_values((array) ($proposal['changed'] ?? [])), 'decision' => $q->decision(), 'why' => $proposal['why'] ?? null,
            'problem' => $waits ? ($proposal['problem'] ?? null) : null, 'cannot' => $waits ? ProposedAction::now($proposal, $q->workspace_id, $conversation)[2] : null,
            'wrote' => $wrote !== null ? ['id' => $wrote->publicId(), 'text' => $said, 'at' => $wrote->created_at?->toIso8601String()] : null,
        ] + ($card !== [] ? ['card' => $card] : []);
    }

    /**
     * El texto de cada pregunta de la historia, en una consulta: qué preguntó y qué le contestaron. De lo que pidió permiso para hacer
     * (0.90.0), también qué decidieron (`allowed`, `denied` o `unsure`, si no se supo si quedó hecho), por qué y qué cambiaron.
     *
     * @param  array<int, mixed>  $publicIds  los `atq_…` de los eventos
     * @return array<string, array{question: string, answer: string|null, kind?: string, decision?: string|null, why?: string|null, changes?: string|null}>
     */
    public static function texts(array $publicIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? TeamQuestions::decode($id) : null, $publicIds))));
        $out = [];
        foreach ($ids !== [] ? TeamQuestion::query()->whereKey($ids)->get(['id', 'kind', 'question', 'answer', 'proposal']) : [] as $q) {
            $out[$q->publicId()] = ['question' => $q->question, 'answer' => $q->answer];
            if ($q->isApproval()) {
                $proposal = (array) $q->proposal;
                $changes = ProposedAction::changes($proposal);
                $why = $proposal['why'] ?? null;
                $out[$q->publicId()] += ['kind' => 'approval', 'decision' => ($proposal['unsure'] ?? false) === true ? 'unsure' : $q->decision(), 'why' => is_string($why) ? $why : null, 'changes' => $changes !== '' ? $changes : null];
            }
        }

        return $out;
    }

    /**
     * Lo que una sugerencia le preguntaría al equipo, para guardarlo con el turno: en un chat real, cifrado como la sugerencia.
     *
     * @return list<array<string, mixed>>|string
     */
    public static function pack(AgentRun $run): array|string
    {
        // De lo que pediría permiso para hacer (0.90.0) basta con qué es: no se va a hacer desde aquí.
        $asks = array_map(fn (array $a) => array_diff_key($a, ['proposal' => true, 'replaces' => true]) + ['when' => $run->teamBack] + (isset($a['proposal']) ? ['kind' => 'approval'] : []), $run->teamAsks);

        return $run->isTest ? $asks : Crypt::encryptString((string) json_encode($asks, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  'question'|'approval'  $kind  lo que no sabe o lo que pediría permiso para hacer (0.90.0)
     * @return list<string> lo que esa sugerencia le preguntaría al equipo
     */
    public static function wouldAsk(mixed $validation, string $kind = 'question'): array
    {
        $asks = is_array($validation) ? ($validation['ask_team'] ?? []) : [];
        if (is_string($asks)) {
            try {
                $asks = json_decode(Crypt::decryptString($asks), true);
            } catch (DecryptException) {
                $asks = [];
            }
        }

        return array_values(array_filter(array_map(fn ($a) => is_array($a) && ($a['kind'] ?? 'question') === $kind ? (string) ($a['question'] ?? '') : '', is_array($asks) ? $asks : []), fn (string $q) => $q !== ''));
    }

    /** @return 'asks'|'doing'|'telling'|'ready' */
    private static function state(TeamQuestion $q): string
    {
        return $q->status === 'pending' ? 'asks' : match ($q->outcome) {
            'team' => 'ready', 'doing' => 'doing', default => 'telling',
        };
    }
}
