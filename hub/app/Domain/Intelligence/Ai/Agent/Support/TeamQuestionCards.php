<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Lo que ve el equipo de las preguntas de la IA (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): la marca en la lista, la tarjeta
 * del chat y las líneas de su historia. Los textos van cifrados en `ai_team_questions`: ni los eventos ni los turnos los repiten.
 *
 * Tres estados: `asks` (la IA espera que alguien conteste), `telling` (ya contestaron y la IA se lo está diciendo al cliente) y
 * `ready` (ya contestaron y le toca enviárselo a una persona; `reason` dice por qué no lo hizo la IA).
 */
final class TeamQuestionCards
{
    /**
     * La marca de cada chat de la lista, en una consulta: cuántas esperan respuesta y hasta cuándo la primera, o que hay una lista
     * para enviar.
     *
     * @param  array<int, mixed>  $conversationIds
     * @return array<string, array{state: 'asks'|'ready', count: int, due_at: string|null}>
     */
    public static function marks(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $out = [];
        foreach (TeamQuestion::query()->whereIn('conversation_id', $conversationIds)->where(TeamQuestions::open(...))->orderBy('due_at')
            ->get(['id', 'conversation_id', 'status', 'outcome', 'due_at']) as $q) {
            $state = self::state($q);
            $mark = $out[$q->conversation_id] ?? null;
            if ($state === 'asks') {
                $out[$q->conversation_id] = ['state' => 'asks', 'count' => ($mark !== null && $mark['state'] === 'asks' ? $mark['count'] : 0) + 1,
                    'due_at' => $mark['due_at'] ?? $q->due_at?->toIso8601String()];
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
    public static function asking(string $conversationId): ?string
    {
        return TeamQuestion::query()->where('conversation_id', $conversationId)->where('status', 'pending')->orderBy('id')->first()?->question;
    }

    /**
     * @param  array<string, string>  $names  quién es cada persona del equipo
     * @return array<string, mixed>
     */
    public static function card(TeamQuestion $q, array $names): array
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
        ];
    }

    /**
     * El texto de cada pregunta de la historia, en una consulta: qué preguntó y qué le contestaron.
     *
     * @param  array<int, mixed>  $publicIds  los `atq_…` de los eventos
     * @return array<string, array{question: string, answer: string|null}>
     */
    public static function texts(array $publicIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? TeamQuestions::decode($id) : null, $publicIds))));
        $out = [];
        foreach ($ids !== [] ? TeamQuestion::query()->whereKey($ids)->get(['id', 'question', 'answer']) : [] as $q) {
            $out[$q->publicId()] = ['question' => $q->question, 'answer' => $q->answer];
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
        $asks = array_map(fn (array $a) => $a + ['when' => $run->teamBack], $run->teamAsks);

        return $run->isTest ? $asks : Crypt::encryptString((string) json_encode($asks, JSON_UNESCAPED_UNICODE));
    }

    /** @return list<string> las preguntas de esa sugerencia */
    public static function wouldAsk(mixed $validation): array
    {
        $asks = is_array($validation) ? ($validation['ask_team'] ?? []) : [];
        if (is_string($asks)) {
            try {
                $asks = json_decode(Crypt::decryptString($asks), true);
            } catch (DecryptException) {
                $asks = [];
            }
        }

        return array_values(array_filter(array_map(fn ($a) => is_array($a) ? (string) ($a['question'] ?? '') : '', is_array($asks) ? $asks : []), fn (string $q) => $q !== ''));
    }

    /** @return 'asks'|'telling'|'ready' */
    private static function state(TeamQuestion $q): string
    {
        return $q->status === 'pending' ? 'asks' : ($q->outcome === 'team' ? 'ready' : 'telling');
    }
}
