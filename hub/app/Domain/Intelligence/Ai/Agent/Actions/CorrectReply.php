<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentTests;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Corregir» una respuesta de la IA sin salir del chat (0.87.0, inteligencia.md §6.25):
 *
 * 1. `propose`: la persona escribe qué debió responder y la IA propone dónde guardarlo, con el antes y el después (`TrainAgent`).
 * 2. `apply`: quien administra el agente lo aplica; los demás lo mandan a revisión. Al aplicarlo puede quedar **una prueba** (ese chat
 *    hasta ese mensaje, con lo que debía responder) y puede **comprobarse** (`check`): corre esa prueba y las que ya hay.
 * 3. `undo`: lo que sabía el agente, la prueba y la respuesta vuelven a como estaban.
 *
 * Comprobar gasta la IA del negocio: nada corre sin que la persona lo pida. Que la prueba no se pueda guardar o correr (los topes, la IA
 * apagada) no pierde la corrección: se aplica igual y se dice por qué.
 *
 * @phpstan-import-type Undo from UndoKnowledgeChanges
 */
final class CorrectReply
{
    /** Lo más largo que puede ser lo que revisa la prueba, sin la frase que lo presenta. */
    private const EXPECTED_MAX = 240;

    public function __construct(
        private readonly TrainAgent $train,
        private readonly UndoKnowledgeChanges $changes,
        private readonly DraftAgentTestCase $draft,
        private readonly SaveAgentTestCase $cases,
        private readonly StartAgentTestRun $runs,
        private readonly IndexKnowledgeSource $index,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Lo que propone la IA. Con `$after` sigue la misma conversación: la persona responde lo que la IA le preguntó o lo escribe de otra
     * forma, y la propuesta de antes se descarta.
     */
    public function propose(Workspace $workspace, AgentTurn $turn, string $userId, string $text, ?AgentTrainingMessage $after = null): AgentTrainingMessage
    {
        $training = null;
        if ($after !== null) {
            $this->train->dismiss($workspace, $after, $userId);
            $training = AgentTraining::query()->where('workspace_id', $workspace->id)->whereKey($after->training_id)->first();
        }

        return $this->train->reply($workspace, $training ?? $this->train->start($workspace, $userId, 'turn', $turn, null, true), $text)['agent'];
    }

    /**
     * Aplica la corrección o la manda a revisión (`$manages` falso).
     *
     * @param  array<int, array{text?: string|null, question?: string|null, skip?: bool}>  $edits
     * @return array{rule?: string, test?: string, check?: string} lo que no se pudo hacer además de aplicarla, en palabras
     */
    public function apply(Workspace $workspace, AgentTurn $turn, AgentTrainingMessage $message, string $userId, bool $manages, array $edits = [], bool $saveTest = false, bool $check = false): array
    {
        return self::alone($message, function () use ($workspace, $turn, $message, $userId, $manages, $edits, $saveTest, $check): array {
            $this->train->apply($workspace, $message, $userId, $manages, $edits);
            if (! $manages) {
                return [];
            }
            $problems = self::waitingRule($workspace, $message);
            if ($saveTest) {
                $problems += self::tried('test', fn () => $this->saveTest($workspace, $turn, $message, $userId, $edits));
            }

            return $check ? $problems + self::tried('check', fn () => $this->start($workspace, $message, $userId)) : $problems;
        });
    }

    /** Comprueba una corrección ya aplicada: corre su prueba y las que ya hay. */
    public function check(Workspace $workspace, AgentTrainingMessage $message, string $userId): AgentTestRun
    {
        return self::alone($message, fn (): AgentTestRun => $this->start($workspace, $message, $userId));
    }

    /** Deja todo como estaba antes de la corrección. */
    public function undo(Workspace $workspace, AgentTurn $turn, AgentTrainingMessage $message, string $userId): void
    {
        self::alone($message, function () use ($workspace, $turn, $message, $userId): void {
            $undo = self::undoOf($message) ?? throw ValidationException::withMessages(['undo' => __('Esta corrección ya no se puede deshacer.')]);
            $turn->refresh();
            DB::transaction(function () use ($workspace, $turn, $message, $userId, $undo): void {
                $this->changes->handle($workspace, $undo, $userId);
                $this->undoTest($workspace, (array) ($message->undo['test'] ?? []), $userId);
                self::undoMark($turn, $message, (array) ($message->undo['turn'] ?? []));
                // Lo que falte por comprobar ya no hace falta: no gasta más.
                AgentTestRun::query()->where('workspace_id', $workspace->id)->whereKey($message->test_run_id)->whereIn('status', ['queued', 'running'])
                    ->update(['status' => 'failed', 'finished_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                $message->forceFill(['change_status' => 'undone', 'undone_by' => $userId, 'undone_at' => Carbon::now(), 'undo' => ['rows' => $message->undo['rows'] ?? []], 'test_case_id' => null])->save();
            });
            $this->audit->handle('agent.correction_undone', null, ['message' => $message->publicId(), 'changes' => count((array) $message->changes)], $workspace->id, null, $userId);
        });
    }

    /**
     * Si una corrección se puede deshacer, con qué. Lo que aplicó otra pantalla («Entrenar», «Por revisar») no lo guarda.
     *
     * @return Undo|null
     */
    public static function undoOf(AgentTrainingMessage $message): ?array
    {
        /** @var Undo|array{rows: list<array<string, mixed>>}|null $undo sin `versions`, ya se deshizo */
        $undo = $message->undo;

        return $message->change_status === 'applied' && isset($undo['versions']) ? $undo : null;
    }

    private function start(Workspace $workspace, AgentTrainingMessage $message, string $userId): AgentTestRun
    {
        $undo = self::undoOf($message) ?? throw ValidationException::withMessages(['check' => __('Esta corrección ya no está aplicada.')]);
        $going = AgentTestRun::query()->where('workspace_id', $workspace->id)->whereKey($message->test_run_id)->whereIn('status', ['queued', 'running'])->first();
        if ($going !== null) {
            return $going;
        }
        // Lo recién guardado se lee en la cola: aquí se lee ya, o la prueba no lo encontraría.
        $ids = array_filter(array_map(fn (int|string $ref): ?string => PrefixedId::decode(KnowledgeSource::ID_PREFIX, (string) $ref), array_keys($undo['versions'])));
        foreach ($ids === [] ? [] : KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->where('status', KnowledgeSource::STATUS_PROCESSING)->get() as $source) {
            $this->index->handle($source);
        }
        $active = fn () => AgentTestCase::query()->where('workspace_id', $workspace->id)->where('status', 'active');
        $own = $message->test_case_id !== null ? $active()->whereKey($message->test_case_id)->first() : null;
        // Con más pruebas que las que caben en una corrida, las que llevan más tiempo sin probarse (`StartAgentTestRun`).
        $others = $active()->when($own !== null, fn ($q) => $q->whereKeyNot($own?->id))->orderByRaw('last_run_at is null desc')->orderBy('last_run_at')->orderBy('id')
            ->limit(AgentTests::perRun() - ($own !== null ? 1 : 0))->get(['id'])->all();
        $cases = array_values(array_filter([$own, ...$others]));
        if ($cases === []) {
            throw ValidationException::withMessages(['check' => __('Todavía no tienes pruebas para comprobar.')]);
        }
        $run = $this->runs->handle($workspace, 'published', array_map(fn (AgentTestCase $c): string => $c->publicId(), $cases), AgentTestRun::CORRECTION, $userId,
            AgentTests::lastResults($workspace->id, array_map(fn (AgentTestCase $c): string => $c->id, $cases), $message->resolved_at ?? Carbon::now()));
        $message->forceFill(['test_run_id' => $run->id])->save();

        return $run;
    }

    /**
     * La prueba de esa respuesta: ese chat hasta ese mensaje, con lo que debía responder. Si ya la tenía por una corrección de antes, se
     * cambia lo que debía responder: no se crea otra igual.
     *
     * @param  array<int, array{text?: string|null, question?: string|null, skip?: bool}>  $edits
     */
    private function saveTest(Workspace $workspace, AgentTurn $turn, AgentTrainingMessage $message, string $userId, array $edits): void
    {
        $chat = Conversation::query()->where('workspace_id', $workspace->id)->whereKey($turn->conversation_id)->firstOrFail();
        $criterion = ['kind' => 'must', 'text' => __('Responder de acuerdo con esto: «:text»', ['text' => self::expected($workspace, $turn, $chat, $message, $edits)])];
        $before = self::previous($workspace, $message);
        $case = $before !== null ? AgentTestCase::query()->where('workspace_id', $workspace->id)->whereKey($before['id'])->first() : null;
        if ($case !== null) {
            $criteria = RunAgentTestCase::criteria($case);
            $others = array_filter($criteria, fn (array $c): bool => $c['text'] !== ($before['text'] ?? null));
            $this->cases->update($case, ['criteria' => array_slice([$criterion, ...$others], 0, AgentTestCase::CRITERIA_MAX), 'status' => 'active'], $userId);
        } else {
            $criteria = null;
            // Lo que mandó sin que el cliente escribiera (retomó el chat o volvió con una respuesta) llega hasta ese mensaje.
            $draft = $this->draft->fromChat($chat, $turn->inbound_message_id ?? $turn->reply_message_id);
            $agent = AgentConfig::published($workspace->id)->agents === [] ? [] : ['agent' => AgentProfile::query()->where('workspace_id', $workspace->id)->whereKey($turn->ai_agent_id)->value('key') ?? AgentProfile::MAIN];
            $case = $this->cases->create($workspace, ['name' => mb_strimwidth((string) end($draft['messages']), 0, 80, '…'), 'messages' => $draft['messages'], 'situation' => $draft['situation'] + $agent, 'criteria' => [$criterion]], 'chat', $userId, $chat->id);
        }
        $message->forceFill(['test_case_id' => $case->id, 'undo' => ['test' => ['id' => $case->id, 'text' => $criterion['text'], 'before' => $criteria]] + (array) $message->undo])->save();
    }

    /**
     * La prueba que dejó una corrección anterior de la misma respuesta.
     *
     * @return array{id: string, text?: string}|null
     */
    private static function previous(Workspace $workspace, AgentTrainingMessage $message): ?array
    {
        $id = PrefixedId::decode(AgentTrainingMessage::ID_PREFIX, (string) (((array) ($message->undo['turn'] ?? []))['taught_training'] ?? ''));
        $last = $id !== null ? AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
        $test = (array) ($last->undo['test'] ?? []);

        return $last?->change_status === 'applied' && is_string($test['id'] ?? null) ? $test : null;
    }

    /**
     * Lo que debía responder, para el juez: lo que escribió la persona o, si cambió la propuesta antes de aplicarla, lo que quedó. Sin el
     * nombre del cliente ni sus datos de contacto; el teléfono o el correo del negocio sí se quedan.
     *
     * @param  array<int, array{text?: string|null, question?: string|null, skip?: bool}>  $edits
     */
    private static function expected(Workspace $workspace, AgentTurn $turn, Conversation $chat, AgentTrainingMessage $message, array $edits): string
    {
        $edited = array_filter($edits, fn (array $e): bool => trim((string) ($e['text'] ?? '')) !== '') !== [];
        $text = $edited ? self::added((array) ($message->undo['rows'] ?? [])) : '';
        $text = trim((string) preg_replace('/\s+/u', ' ', $text !== '' ? $text : self::written($workspace, $message)));
        $contact = Contact::query()->where('workspace_id', $workspace->id)->whereKey($chat->contact_id)->first();
        $phone = substr((string) preg_replace('/\D/', '', (string) $contact?->phone), -7);
        if (($phone !== '' && str_contains((string) preg_replace('/\D/', '', $text), $phone)) || ((string) $contact?->email !== '' && mb_stripos($text, (string) $contact?->email) !== false)) {
            $text = (string) PiiScrubber::scrub($text);
        }

        return mb_strimwidth(TrainAgent::withoutNames($text, TrainAgent::contactNames($workspace, $turn)), 0, self::EXPECTED_MAX, '…');
    }

    /** Lo que escribió la persona desde la última propuesta (con lo que la IA le haya preguntado en el medio). */
    private static function written(Workspace $workspace, AgentTrainingMessage $message): string
    {
        $said = [];
        foreach (AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->where('training_id', $message->training_id)->where('id', '<', $message->id)->orderBy('id')->get() as $m) {
            $said = $m->role === 'owner' ? [...$said, trim($m->text)] : ($m->changes !== null ? [] : $said);
        }

        return implode(' ', $said);
    }

    /**
     * Las frases nuevas de unos cambios: al editar un texto largo, solo lo que no decía antes.
     *
     * @param  array<array-key, mixed>  $rows
     */
    private static function added(array $rows): string
    {
        $new = [];
        foreach ($rows as $row) {
            $before = KnowledgeText::normalize((string) ($row['before'] ?? ''));
            foreach (preg_split('/(?<=[.!?])\s+|\n+/u', (string) ($row['after'] ?? '')) ?: [] as $phrase) {
                if (trim($phrase) !== '' && ! str_contains($before, KnowledgeText::normalize($phrase))) {
                    $new[] = trim($phrase);
                }
            }
        }

        return implode(' ', $new);
    }

    /** @param array<string, mixed> $test lo que guardó `saveTest` */
    private function undoTest(Workspace $workspace, array $test, string $userId): void
    {
        $case = is_string($test['id'] ?? null) ? AgentTestCase::query()->where('workspace_id', $workspace->id)->whereKey($test['id'])->first() : null;
        if ($case === null) {
            return;
        }
        $criteria = RunAgentTestCase::criteria($case);
        $mine = array_filter($criteria, fn (array $c): bool => $c['text'] === ($test['text'] ?? null));
        if (is_array($test['before'] ?? null)) {
            $mine !== [] && $this->cases->update($case, ['criteria' => $test['before']], $userId);
        } elseif (count($mine) === count($criteria)) {
            // Si alguien le agregó más que revisar, la prueba es suya y se queda.
            $this->cases->delete($case, $userId);
        }
    }

    /** @param array<string, mixed> $before lo que decía el turno (`TrainAgent::marks`) */
    private static function undoMark(AgentTurn $turn, AgentTrainingMessage $message, array $before): void
    {
        $validation = (array) ($turn->validation ?? []);
        if (($validation['taught_training'] ?? null) !== $message->publicId()) {
            return;
        }
        unset($validation['taught_training']);
        if (is_string($before['taught_training'] ?? null)) {
            $validation['taught_training'] = $before['taught_training'];
        }
        $turn->forceFill(['validation' => $validation]);
        if ($turn->review_status === 'wrong') {
            $turn->forceFill(['review_status' => $before['review_status'] ?? null, 'flagged' => (bool) ($before['flagged'] ?? false), 'reviewed_by' => $before['reviewed_by'] ?? null]);
        }
        $turn->save();
    }

    /**
     * Con el tope de reglas activas lleno, la nueva queda esperando: se dice, porque el agente todavía no la usa.
     *
     * @return array{rule?: string}
     */
    private static function waitingRule(Workspace $workspace, AgentTrainingMessage $message): array
    {
        $ids = array_filter(array_map(fn (string $ref): ?string => PrefixedId::decode(AgentLesson::ID_PREFIX, $ref), (array) ($message->undo['created'] ?? [])));
        if ($ids === [] || ! AgentLesson::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->where('status', 'pending')->exists()) {
            return [];
        }

        return ['rule' => __('Ya tienes :max reglas activas, así que esta quedó esperando y la IA todavía no la usa. Quita una que ya no sirva en «Lo que aprendió» y activa esta.', ['max' => (int) config('igr-ai.learning.max_active', 40)])];
    }

    /** @return array<string, string> */
    private static function tried(string $what, Closure $do): array
    {
        try {
            $do();

            return [];
        } catch (ValidationException $e) {
            return [$what => $e->getMessage()];
        }
    }

    /**
     * De a una acción por corrección: dos clics seguidos no aplican ni gastan dos veces.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    private static function alone(AgentTrainingMessage $message, Closure $do): mixed
    {
        try {
            return Cache::lock('igr-agent:correction:'.$message->id, 60)->block(15, function () use ($message, $do) {
                $message->refresh();

                return $do();
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['changes' => __('Esta corrección se está guardando. Espera un momento y vuelve a intentarlo.')]);
        }
    }
}
