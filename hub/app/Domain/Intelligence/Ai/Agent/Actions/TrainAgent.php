<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Http\AgentProposalController;
use App\Domain\Intelligence\Ai\Agent\Http\AgentReviewController;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeChanges;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyBasis;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Entrenar» (0.38.0, inteligencia.md §6.20): un chat donde el agente con IA aprende de una persona del equipo. El agente
 * pregunta lo que le falta (lo de «Te pregunta», las partes vacías de la ficha), recibe correcciones («así no se responde
 * a eso») y, con cada respuesta, propone dónde guardarlo: la ficha, una pregunta frecuente, una regla o una sección de
 * las instrucciones, editando o borrando lo de antes para que nada choque ni se repita.
 *
 * - **Nada cambia solo.** Los cambios se muestran con el antes y el después y se aplican con «Aplicar» (quien administra
 *   la bandeja, por ApplyKnowledgeChanges: se publica directo y queda en el borrador) o se mandan a «Por revisar» como
 *   una propuesta `taught` (quien solo atiende la bandeja). La persona puede cambiar el texto antes.
 * - **La IA no inventa** (función `agent_trainer`, grupo `main`, salida estructurada): los textos nuevos solo llevan cifras
 *   que dijo la persona en esta conversación o que ya estaban en lo que toca (NumberValidator); un cambio que no cumple
 *   se descarta. Solo toca lo que se puede cambiar (KnowledgeChanges); los documentos, las páginas y los procedimientos
 *   no.
 * - **Sin IA** (apagada, sin cupo o si falla), con reglas: lo que responde a una parte de la ficha va a esa parte, la
 *   respuesta a una pregunta de «Te pregunta» va como pregunta frecuente y una corrección corta, como regla.
 * - **Sin datos de clientes:** al corregir una respuesta, lo que escribió el cliente y lo que respondió el agente van sin
 *   correos ni teléfonos (PiiScrubber) y sin el nombre del contacto.
 * - **Desde el chat** (0.87.0, `CorrectReply`): la misma conversación, sin salir del mensaje que se corrige. Va aparte de la que la persona
 *   tenga abierta en «Entrenar», propone el cambio de una vez y guarda cómo estaba todo, para «Deshacer».
 */
final class TrainAgent
{
    public const FEATURE = 'agent_trainer';

    /** Lo más largo que puede escribir la persona en un mensaje. */
    public const TEXT_MAX = 2000;

    /** Cuántos mensajes de la conversación ve la IA. */
    private const HISTORY = 12;

    private const MAX_CHANGES = 6;

    /** Una parte más larga que esto se le muestra cortada a la IA y no se reescribe desde aquí (solo se puede borrar). */
    private const ITEM_CHARS = 1500;

    /** Tope de lo que sabe en el pedido (en caracteres): primero lo más parecido a lo que se habla. */
    private const PROMPT_CHARS = 45000;

    private const REPLY_MAX = 700;

    private const NEXT_MAX = 240;

    public function __construct(
        private readonly AiGateway $ai,
        private readonly NumberValidator $numbers,
        private readonly ApplyKnowledgeChanges $changes,
        private readonly AnswerAgentQuestion $answers,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Empieza una conversación (cierra la que la persona tenía abierta) con la primera pregunta del agente.
     *
     * @param  bool  $inChat  se corrige desde el chat (0.87.0): va aparte y no cierra la de «Entrenar»
     */
    public function start(Workspace $workspace, string $userId, string $kind, ?AgentTurn $turn = null, ?AgentQuestion $question = null, bool $inChat = false): AgentTraining
    {
        $kind = in_array($kind, AgentTraining::KINDS, true) ? $kind : 'free';
        $context = ['kind' => $kind];
        if ($kind === 'turn') {
            if ($turn === null) {
                throw ValidationException::withMessages(['turn' => __('Elige la respuesta que quieres corregir.')]);
            }
            $names = self::contactNames($workspace, $turn);
            $context += array_filter([
                'turn' => $turn->publicId(),
                'customer' => self::scrub(self::asked($turn), 500, $names),
                'alone' => $turn->conversation_id !== null && $turn->inbound_message_id === null,
                'reply' => self::scrub(AgentReviewController::replyText($turn), 1500, $names),
                'used' => self::used($workspace, $turn),
            ]);
        }
        if ($kind === 'question') {
            if ($question === null || $question->status !== 'pending') {
                throw ValidationException::withMessages(['question' => __('Esa pregunta ya no está pendiente.')]);
            }
            $context['question'] = $question->publicId();
        }

        return DB::transaction(function () use ($workspace, $userId, $kind, $context, $turn, $question, $inChat) {
            if (! $inChat) {
                AgentTraining::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->where('status', 'open')
                    ->update(['status' => 'closed', 'updated_at' => Carbon::now()]);
            }
            $training = AgentTraining::query()->create([
                'workspace_id' => $workspace->id, 'user_id' => $userId, 'status' => $inChat ? AgentTraining::IN_CHAT : 'open', 'context' => $context,
                'conversation_id' => $kind === 'turn' ? $turn?->conversation_id : null, 'last_message_at' => Carbon::now(),
            ]);
            [$text, $ask] = match ($kind) {
                'turn' => [__('Revisemos esta respuesta mía. ¿Qué hice mal o qué debí responder? Cuéntamelo con tus palabras y lo corrijo.'), ['kind' => 'turn']],
                'question' => [(string) $question?->question, ['kind' => 'question', 'question' => (string) $question?->publicId()]],
                'interview' => self::nextAsk($workspace, []),
                default => [__('¿Qué quieres enseñarme o corregirme? Puede ser un dato del negocio, cómo responder a algo o algo que hice mal en un chat.'), ['kind' => 'free']],
            };
            if ($kind === 'interview') {
                $text = __('Te voy a hacer preguntas para conocer mejor tu negocio. Responde con tus palabras y yo lo ordeno donde va.')."\n\n".$text;
            }
            AgentTrainingMessage::query()->create([
                'workspace_id' => $workspace->id, 'training_id' => $training->id, 'role' => 'agent', 'text' => $text, 'ask' => $ask,
            ]);

            return $training;
        });
    }

    /**
     * La persona responde: el agente entiende, propone los cambios y hace la siguiente pregunta.
     *
     * @return array{owner: AgentTrainingMessage, agent: AgentTrainingMessage}
     */
    public function reply(Workspace $workspace, AgentTraining $training, string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            throw ValidationException::withMessages(['text' => __('Escribe lo que quieres enseñarle.')]);
        }
        if ($training->status === 'closed') {
            throw ValidationException::withMessages(['text' => __('Esta conversación ya terminó. Empieza una nueva.')]);
        }
        $history = AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->where('training_id', $training->id)->orderBy('id')->get();
        $lastAsk = (array) ($history->where('role', 'agent')->last()->ask ?? []);
        $owner = AgentTrainingMessage::query()->create([
            'workspace_id' => $workspace->id, 'training_id' => $training->id, 'role' => 'owner', 'text' => mb_substr($text, 0, self::TEXT_MAX),
        ]);
        $history->push($owner);
        $asked = array_values($history->where('role', 'agent')->map(fn (AgentTrainingMessage $m) => self::askKey((array) ($m->ask ?? [])))->filter()->all());
        $next = ! $training->inChat() && ($training->kind() === 'interview' || in_array($lastAsk['kind'] ?? '', ['profile', 'question'], true)) ? self::nextAsk($workspace, $asked) : null;

        $draft = $this->ask($workspace, $training, array_values($history->all()), $next) ?? $this->byRules($workspace, $training, $lastAsk, $text, $next);
        if (($lastAsk['kind'] ?? '') === 'question' && ($lastAsk['question'] ?? '') !== '') {
            // La pregunta de «Te pregunta» que la persona estaba respondiendo: queda respondida al aplicar.
            $draft['ask']['answering'] = (string) $lastAsk['question'];
        }
        $agent = AgentTrainingMessage::query()->create([
            'workspace_id' => $workspace->id, 'training_id' => $training->id, 'role' => 'agent', 'text' => $draft['text'], 'ask' => $draft['ask'],
            'changes' => $draft['changes'] !== [] ? $draft['changes'] : null, 'versions' => $draft['changes'] !== [] ? $draft['versions'] : null,
            'change_status' => $draft['changes'] !== [] ? 'pending' : null, 'origin' => $draft['origin'],
        ]);
        $training->forceFill(['last_message_at' => Carbon::now()])->save();

        return ['owner' => $owner, 'agent' => $agent];
    }

    /**
     * Aplica los cambios de un mensaje (quien administra la bandeja) o los manda a «Por revisar» (quien no). `$edits`
     * cambia el texto de un cambio o lo quita (`skip`) antes.
     *
     * @param  array<int, array{text?: string|null, question?: string|null, skip?: bool}>  $edits
     */
    public function apply(Workspace $workspace, AgentTrainingMessage $message, string $userId, bool $canApply, array $edits = []): AgentTrainingMessage
    {
        if ($message->role !== 'agent' || $message->change_status !== 'pending') {
            throw ValidationException::withMessages(['changes' => __('Estos cambios ya no están pendientes.')]);
        }
        $versions = (array) ($message->versions ?? []);
        foreach (KnowledgeInventory::versions($workspace, array_keys($versions)) as $ref => $now) {
            if ($now !== ($versions[$ref] ?? null)) {
                $message->forceFill(['change_status' => 'stale'])->save();
                throw ValidationException::withMessages(['changes' => __('Algo de lo que toca este cambio se modificó mientras tanto. Cuéntamelo otra vez y lo vuelvo a ordenar.')]);
            }
        }
        $changes = $this->edited($workspace, array_values((array) ($message->changes ?? [])), $edits);
        if ($changes === []) {
            throw ValidationException::withMessages(['changes' => __('No quedó ningún cambio para aplicar.')]);
        }
        $training = AgentTraining::query()->where('workspace_id', $workspace->id)->whereKey($message->training_id)->firstOrFail();
        if (! $canApply) {
            return $this->send($workspace, $training, $message, $changes, $userId);
        }
        $turn = self::turnOf($workspace, $training);
        $context = (array) ($training->context ?? []);
        // Desde el chat (0.87.0): cómo estaba todo, para «Deshacer», y el antes y el después para volver a verlo.
        $rows = $training->inChat() ? AgentProposalController::changeRows($workspace, $changes) : null;
        $watch = $rows !== null ? UndoKnowledgeChanges::watch($workspace, $changes) : null;
        $created = $this->changes->handle($workspace, $changes, $userId, 'training', [
            'turn' => $turn?->id, 'conversation' => $turn?->conversation_id,
            'example' => array_filter(['customer' => $context['customer'] ?? null, 'ai' => $context['reply'] ?? null]) ?: null,
        ], 'changes');
        $message->forceFill(['changes' => $changes, 'change_status' => 'applied', 'resolved_by' => $userId, 'resolved_at' => Carbon::now()]
            + ($watch !== null ? ['undo' => $watch($created) + ['rows' => $rows, 'turn' => $turn !== null ? self::marks($turn) : null]] : []))->save();
        self::markTaught($turn, $message, $userId);
        $question = self::questionOf($workspace, (string) (($training->context ?? [])['question'] ?? ''))
            ?? self::questionOf($workspace, (string) (((array) ($message->ask ?? []))['answering'] ?? ''));
        if ($question !== null && $question->status === 'pending') {
            $answer = (string) (AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->where('training_id', $training->id)
                ->where('role', 'owner')->where('id', '<', $message->id)->orderByDesc('id')->first()->text ?? '');
            $this->answers->markAnswered($workspace, $question, mb_substr($answer, 0, 2000), self::savedAs($changes), null, $userId);
        }
        $this->audit->handle($training->inChat() ? 'agent.reply_corrected' : 'agent.trained', null, [
            'training' => $training->publicId(), 'message' => $message->publicId(), 'kind' => $training->kind(),
            'changes' => count($changes), 'created' => $created,
        ], $workspace->id, null, $userId);

        return $message;
    }

    /**
     * Lo que decía el turno antes de corregirlo, para «Deshacer».
     *
     * @return array{review_status: string|null, flagged: bool, reviewed_by: string|null, taught_training: string|null}
     */
    private static function marks(AgentTurn $turn): array
    {
        $taught = ((array) ($turn->validation ?? []))['taught_training'] ?? null;

        return ['review_status' => $turn->review_status, 'flagged' => (bool) $turn->flagged, 'reviewed_by' => $turn->reviewed_by, 'taught_training' => is_string($taught) ? $taught : null];
    }

    /** La respuesta corregida queda marcada: aplicada o mandada a revisión (0.87.0), el chat lo dice en el mensaje. */
    private static function markTaught(?AgentTurn $turn, AgentTrainingMessage $message, string $userId): void
    {
        if ($turn === null) {
            return;
        }
        $validation = (array) ($turn->validation ?? []);
        $validation['taught_training'] = $message->publicId();
        $turn->forceFill(['review_status' => 'wrong', 'flagged' => true, 'reviewed_by' => $userId, 'validation' => $validation])->save();
    }

    public function dismiss(Workspace $workspace, AgentTrainingMessage $message, string $userId): AgentTrainingMessage
    {
        if ($message->change_status === 'pending' || $message->change_status === 'stale') {
            $message->forceFill(['change_status' => 'dismissed', 'resolved_by' => $userId, 'resolved_at' => Carbon::now()])->save();
        }

        return $message;
    }

    /** La propuesta que mandó a revisión quien entrenó se aplicó o se descartó en «Por revisar»: el chat lo dice. */
    public static function proposalResolved(AgentProposal $proposal): void
    {
        if ($proposal->kind !== 'taught' || ! in_array($proposal->status, ['applied', 'dismissed'], true)) {
            return;
        }
        AgentTrainingMessage::query()->where('workspace_id', $proposal->workspace_id)->where('proposal_id', $proposal->id)
            ->update(['change_status' => $proposal->status, 'resolved_by' => $proposal->resolved_by, 'resolved_at' => $proposal->resolved_at, 'updated_at' => Carbon::now()]);
    }

    /**
     * La siguiente pregunta, con reglas: primero lo que espera en «Te pregunta», después las partes vacías de la ficha
     * (sin envíos ni cambios si no vende productos; sin horario si ya está en Tu negocio) y si no, una abierta.
     *
     * @param  list<string>  $asked  lo que ya preguntó en esta conversación (askKey)
     * @return array{0: string, 1: array{kind: string, key?: string, question?: string}}
     */
    public static function nextAsk(Workspace $workspace, array $asked): array
    {
        $pending = AgentQuestion::query()->where('workspace_id', $workspace->id)->where('status', 'pending')
            ->orderByDesc('asks')->orderBy('id')->limit(20)->get();
        foreach ($pending as $q) {
            if (! in_array('question:'.$q->publicId(), $asked, true)) {
                return [$q->question, ['kind' => 'question', 'question' => $q->publicId()]];
            }
        }
        $filled = AgentSettings::current($workspace->id)->profileTexts();
        if (BusinessHours::of($workspace) !== null) {
            $filled['hours'] = 'business_hours';
        }
        $store = DB::table('sites')->where('workspace_id', $workspace->id)->whereIn('status', ['connected', 'degraded'])->tap(SiteCapabilities::onlyShops(...))->exists();
        foreach (GenerateAgentQuestions::PROFILE_ASKS as $key) {
            if (isset($filled[$key]) || in_array('profile:'.$key, $asked, true) || (! $store && in_array($key, GenerateAgentQuestions::STORE_ONLY, true))) {
                continue;
            }

            return [GenerateAgentQuestions::profileQuestion($key), ['kind' => 'profile', 'key' => $key]];
        }

        return [__('¿Hay algo que quieras que responda distinto, o algo nuevo que deba saber? Si te acuerdas de un chat donde me equivoqué, cuéntamelo.'), ['kind' => 'free']];
    }

    /** @param array{kind?: string, key?: string, question?: string} $ask */
    private static function askKey(array $ask): ?string
    {
        return match ($ask['kind'] ?? '') {
            'profile' => 'profile:'.($ask['key'] ?? ''),
            'question' => 'question:'.($ask['question'] ?? ''),
            default => null,
        };
    }

    /**
     * Le pide a la IA qué entendió, los cambios y la siguiente pregunta. Null si no pudo (se ordena con reglas).
     *
     * @param  list<AgentTrainingMessage>  $history
     * @param  array{0: string, 1: array<string, string>}|null  $next
     * @return array{text: string, ask: array<string, string>, changes: list<array<string, string>>, versions: array<string, string>, origin: string}|null
     */
    private function ask(Workspace $workspace, AgentTraining $training, array $history, ?array $next): ?array
    {
        $limit = (int) config('igr-ai.learning.trainer_daily_calls', 200);
        $key = 'igr-agent:trainer:'.$workspace->id.':'.now()->format('Ymd');
        Cache::add($key, 0, 90000);
        if ((int) Cache::increment($key) > $limit) {
            return null;
        }
        $recent = array_slice($history, -self::HISTORY);
        $ownerTexts = array_values(array_map(fn (AgentTrainingMessage $m) => $m->text, array_filter($history, fn (AgentTrainingMessage $m) => $m->role === 'owner')));
        $context = (array) ($training->context ?? []);
        $items = self::fit(KnowledgeInventory::items($workspace, false), implode(' ', [...array_slice($ownerTexts, -3), $context['customer'] ?? '']));
        $aliases = [];
        $byRef = [];
        foreach ($items as $i => $item) {
            $aliases['r'.($i + 1)] = $item['ref'];
            $byRef[$item['ref']] = $item;
        }
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(),
                self::prompt($workspace, $training, $items, $recent, $next), self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = $result->json;
        if ($result->refused() || ! is_array($json) || ! is_string($json['respuesta'] ?? null)) {
            return null;
        }
        $facts = [...$ownerTexts, (string) ($context['customer'] ?? ''), (string) ($context['reply'] ?? '')];
        $alias = fn ($a): ?string => $aliases[strtolower(trim((string) $a, " []\t"))] ?? null;
        $changes = [];
        foreach (array_slice((array) ($json['cambios'] ?? []), 0, self::MAX_CHANGES) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $op = match ((string) ($c['accion'] ?? '')) {
                'editar' => 'edit', 'borrar' => 'delete', 'crear' => 'create', default => null,
            };
            $target = match ((string) ($c['destino'] ?? '')) {
                'faq' => 'faq', 'regla' => 'rule', 'ficha' => 'profile', default => null,
            };
            if ($op === null) {
                continue;
            }
            $change = KnowledgeChanges::valid(array_filter([
                'op' => $op, 'ref' => $op === 'create' ? null : $alias($c['item'] ?? ''), 'target' => $op === 'create' ? $target : null,
                'key' => $op === 'create' && $target === 'profile' ? (string) ($c['campo_ficha'] ?? '') : null,
                'question' => trim((string) ($c['pregunta'] ?? '')) ?: null, 'text' => trim((string) ($c['texto'] ?? '')) ?: null,
            ], fn ($v) => $v !== null && $v !== ''), null, $byRef);
            if ($change === null || self::sameChange($changes, $change)) {
                continue;
            }
            $touched = isset($change['ref']) ? [trim(($byRef[$change['ref']]['question'] ?? '').' '.$byRef[$change['ref']]['text'])] : [];
            if ($this->numbers->exact(trim(($change['question'] ?? '').' '.($change['text'] ?? '')), [...$facts, ...$touched])->ok()) {
                $changes[] = $change;
            }
        }
        $known = [...$facts, ...array_map(fn (array $i) => trim(($i['question'] ?? '').' '.$i['text']), $items)];
        $reply = self::clean((string) $json['respuesta'], self::REPLY_MAX);
        if ($reply === '' || ! $this->numbers->exact($reply, $known)->ok()) {
            $reply = $changes !== [] ? __('Esto es lo que cambiaría. Revísalo y, si está bien, aplícalo.') : __('Entendido.');
        }
        $question = self::clean((string) ($json['siguiente_pregunta'] ?? ''), self::NEXT_MAX);
        // Desde el chat (0.87.0) se corrige una respuesta y ya: con el cambio listo no sigue preguntando.
        if ($question !== '' && (($training->inChat() && $changes !== []) || ! $this->numbers->exact($question, $known)->ok())) {
            $question = '';
        }
        $ask = ['kind' => 'ai'];
        if ($question === '' && $next !== null && $changes !== []) {
            [$question, $ask] = $next;
        } elseif ($next !== null && $question !== '' && KnowledgeText::normalize($question) === KnowledgeText::normalize($next[0])) {
            $ask = $next[1];
        }
        $versions = [];
        foreach (KnowledgeChanges::refs($changes) as $ref) {
            $versions[$ref] = $byRef[$ref]['version'];
        }

        return ['text' => trim($reply.($question !== '' ? "\n\n".$question : '')), 'ask' => $ask, 'changes' => $changes, 'versions' => $versions, 'origin' => 'ai'];
    }

    /**
     * Sin IA, con reglas, según lo que preguntó el agente: una parte de la ficha va a esa parte; una pregunta de «Te
     * pregunta», como pregunta frecuente; una corrección o algo suelto y corto, como regla.
     *
     * @param  array{kind?: string, key?: string, question?: string}  $lastAsk
     * @param  array{0: string, 1: array<string, string>}|null  $next
     * @return array{text: string, ask: array<string, string>, changes: list<array<string, string>>, versions: array<string, string>, origin: string}
     */
    private function byRules(Workspace $workspace, AgentTraining $training, array $lastAsk, string $text, ?array $next): array
    {
        $change = null;
        $said = '';
        $kind = $lastAsk['kind'] ?? 'free';
        if ($kind === 'profile' && in_array($lastAsk['key'] ?? '', AgentSettings::PROFILE_KEYS, true)) {
            $key = (string) $lastAsk['key'];
            $change = KnowledgeChanges::valid(['op' => 'create', 'target' => 'profile', 'key' => $key, 'text' => $text], null, []);
            $said = __('Lo guardo en «:part» de mi ficha.', ['part' => __(PromptBuilder::PROFILE_LABELS[$key])]);
        } elseif ($kind === 'question') {
            $question = AgentQuestion::query()->where('workspace_id', $workspace->id)->whereKey((string) PrefixedId::decode(AgentQuestion::ID_PREFIX, (string) ($lastAsk['question'] ?? '')))->first();
            $situation = trim((string) ($question?->context['situation'] ?? '')) ?: (string) $question?->question;
            $change = $situation !== '' ? KnowledgeChanges::valid(['op' => 'create', 'target' => 'faq', 'question' => mb_substr($situation, 0, KnowledgeChanges::FAQ_QUESTION_MAX), 'text' => $text], null, []) : null;
            $said = __('Lo guardo como pregunta frecuente.');
        } elseif ($kind === 'turn' && mb_strlen($text) > 280 && ($customer = (string) (($training->context ?? [])['customer'] ?? '')) !== '') {
            $change = KnowledgeChanges::valid(['op' => 'create', 'target' => 'faq', 'question' => mb_substr($customer, 0, KnowledgeChanges::FAQ_QUESTION_MAX), 'text' => $text], null, []);
            $said = __('Lo guardo como pregunta frecuente para la próxima vez.');
        } else {
            $change = KnowledgeChanges::valid(['op' => 'create', 'target' => 'rule', 'text' => $text], null, []);
            $said = __('Lo guardo como regla para la próxima vez.');
        }
        if ($change === null) {
            $said = __('Ahora no puedo ordenarlo solo porque la IA no está disponible. Escríbelo más corto, como una regla, o guárdalo en «Lo que sabe».');
        }
        $ask = ['kind' => 'free'];
        $question = '';
        if ($next !== null) {
            [$question, $ask] = $next;
        }

        return [
            'text' => trim($said.($question !== '' ? "\n\n".$question : '')), 'ask' => $ask,
            'changes' => $change !== null ? [$change] : [], 'versions' => [], 'origin' => 'rules',
        ];
    }

    /**
     * Los cambios con lo que la persona editó: el texto nuevo pasa otra vez por KnowledgeChanges con lo que hay ahora.
     *
     * @param  list<array<string, string>>  $changes
     * @param  array<int, array{text?: string|null, question?: string|null, skip?: bool}>  $edits
     * @return list<array<string, string>>
     */
    private function edited(Workspace $workspace, array $changes, array $edits): array
    {
        $out = [];
        foreach ($changes as $i => $c) {
            $edit = (array) ($edits[$i] ?? []);
            if (($edit['skip'] ?? false) === true) {
                continue;
            }
            if (($c['op'] ?? '') !== 'delete') {
                if (isset($edit['text']) && trim((string) $edit['text']) !== '') {
                    $c['text'] = trim((string) $edit['text']);
                }
                if (isset($edit['question']) && trim((string) $edit['question']) !== '') {
                    $c['question'] = trim((string) $edit['question']);
                }
            }
            $byRef = [];
            if (isset($c['ref']) && ($item = KnowledgeInventory::find($workspace, (string) $c['ref'])) !== null) {
                $byRef[$item['ref']] = $item;
            }
            $valid = KnowledgeChanges::valid($c, null, $byRef);
            if ($valid === null) {
                throw ValidationException::withMessages(["edits.{$i}.text" => __('Este cambio no se puede guardar así: revisa que no esté vacío ni sea demasiado largo.')]);
            }
            $out[] = $valid;
        }

        return $out;
    }

    /**
     * Quien no administra la bandeja: los cambios van a «Por revisar» como una propuesta `taught` y se avisa a quien la
     * administra.
     *
     * @param  list<array<string, string>>  $changes
     */
    private function send(Workspace $workspace, AgentTraining $training, AgentTrainingMessage $message, array $changes, string $userId): AgentTrainingMessage
    {
        $versions = array_intersect_key((array) ($message->versions ?? []), array_flip(KnowledgeChanges::refs($changes)));
        $name = trim((string) DB::table('users')->where('id', $userId)->value('name')) ?: __('Alguien del equipo');
        $proposal = AgentProposal::query()->create([
            'workspace_id' => $workspace->id, 'kind' => 'taught', 'impact' => 'medium', 'title' => self::title($workspace, $changes),
            'summary' => $training->inChat() ? __(':name corrigió una respuesta desde el chat.', ['name' => $name]) : __(':name lo enseñó en «Entrenar».', ['name' => $name]), 'question' => null,
            'options' => [['label' => __('Aplicar'), 'changes' => $changes]], 'refs' => KnowledgeChanges::refs($changes), 'versions' => $versions,
            'status' => 'pending', 'origin' => 'training', 'fingerprint' => AgentProposal::fingerprintOf('taught', $versions + ['@message' => $message->id]),
        ]);
        $message->forceFill(['changes' => $changes, 'change_status' => 'sent', 'proposal_id' => $proposal->id])->save();
        self::markTaught(self::turnOf($workspace, $training), $message, $userId);
        $admins = DB::table('workspace_user')->where('workspace_id', $workspace->id)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('manageInbox') === true)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        $admins = array_values($admins);
        if ($admins !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'agent.knowledge', group: 'conversations',
                title: __(':name le enseñó algo a tu agente con IA', ['name' => $name]),
                body: $proposal->title, path: 'bandeja/agente?seccion=revisar&parte=orden',
                dedupe: 'agent-taught:'.$message->id, userIds: $admins,
            ));
        }
        $this->audit->handle('agent.training_sent', null, ['training' => $training->publicId(), 'message' => $message->publicId(),
            'proposal' => $proposal->publicId(), 'changes' => count($changes)], $workspace->id, null, $userId);

        return $message;
    }

    /**
     * El título de lo que se manda a revisión, en palabras.
     *
     * @param  list<array<string, string>>  $changes
     */
    public static function title(Workspace $workspace, array $changes): string
    {
        $c = $changes[0];
        $label = isset($c['ref']) ? (string) (KnowledgeInventory::find($workspace, (string) $c['ref'])['label'] ?? '') : '';
        $first = match (true) {
            $c['op'] === 'create' && $c['target'] === 'faq' => __('Nueva pregunta frecuente: :q', ['q' => $c['question'] ?? '']),
            $c['op'] === 'create' && $c['target'] === 'rule' => __('Nueva regla: :r', ['r' => $c['text'] ?? '']),
            $c['op'] === 'create' => __('Agregar a la ficha › :p', ['p' => __(PromptBuilder::PROFILE_LABELS[$c['key'] ?? 'other'] ?? '')]),
            $c['op'] === 'delete' => __('Quitar: :l', ['l' => $label]),
            default => __('Cambiar: :l', ['l' => $label]),
        };
        $rest = count($changes) - 1;

        return mb_strimwidth(self::clean($first, 400), 0, 140, '…').($rest > 0 ? ' '.trans_choice('{1}y 1 cambio más|[2,*]y :count cambios más', $rest, ['count' => $rest]) : '');
    }

    /**
     * Lo que se guardó, para la pregunta de «Te pregunta» que se respondió entrenando.
     *
     * @param  list<array<string, string>>  $changes
     */
    private static function savedAs(array $changes): string
    {
        foreach ($changes as $c) {
            $type = $c['target'] ?? (str_starts_with((string) ($c['ref'] ?? ''), 'profile:') ? 'profile' : (str_starts_with((string) ($c['ref'] ?? ''), 'agl_') ? 'rule' : 'faq'));

            return match ($type) {
                'rule' => 'lesson', 'profile' => 'profile', default => 'faq',
            };
        }

        return 'faq';
    }

    private static function turnOf(Workspace $workspace, AgentTraining $training): ?AgentTurn
    {
        $id = PrefixedId::decode(AgentTurn::ID_PREFIX, (string) (($training->context ?? [])['turn'] ?? ''));

        return $id !== null ? AgentTurn::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
    }

    private static function questionOf(Workspace $workspace, string $publicId): ?AgentQuestion
    {
        $id = $publicId !== '' ? PrefixedId::decode(AgentQuestion::ID_PREFIX, $publicId) : null;

        return $id !== null ? AgentQuestion::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
    }

    /**
     * @param  list<array<string, string>>  $changes
     * @param  array<string, string>  $change
     */
    private static function sameChange(array $changes, array $change): bool
    {
        $same = fn (array $c): string => ($c['target'] ?? '').'|'.($c['key'] ?? '').'|'.KnowledgeText::normalize(($c['question'] ?? '').' '.($c['text'] ?? ''));
        foreach ($changes as $c) {
            if (isset($change['ref']) && ($c['ref'] ?? null) === $change['ref']) {
                return true;
            }
            if (($change['op'] ?? '') === 'create' && ($c['op'] ?? '') === 'create' && $same($c) === $same($change)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que sabe, dentro del tope del pedido: la ficha, las instrucciones y las reglas siempre; las preguntas frecuentes,
     * los textos y los procedimientos, primero los que más se parecen a lo que se habla. Una parte muy larga se muestra
     * cortada y no se reescribe (solo se puede borrar).
     *
     * @param  list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $items
     * @return list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>
     */
    private static function fit(array $items, string $about): array
    {
        $terms = KnowledgeText::terms($about);
        $score = function (array $item) use ($terms): int {
            $hay = ' '.KnowledgeText::normalize(($item['question'] ?? '').' '.$item['text']).' ';
            $n = 0;
            foreach ($terms as $t) {
                $n += str_contains($hay, ' '.$t) ? 1 : 0;
            }

            return $n;
        };
        $always = [];
        $ranked = [];
        foreach ($items as $i => $item) {
            if (mb_strlen($item['text']) > self::ITEM_CHARS) {
                $item['text'] = mb_substr($item['text'], 0, self::ITEM_CHARS).' […]';
                $item['editable'] = false;
            }
            if (in_array($item['type'], ['profile', 'instructions', 'rule'], true)) {
                $always[] = $item;
            } else {
                $ranked[] = ['item' => $item, 'score' => $score($item), 'i' => $i];
            }
        }
        usort($ranked, fn (array $a, array $b) => [$b['score'], $a['i']] <=> [$a['score'], $b['i']]);
        $out = $always;
        $used = array_sum(array_map(fn (array $i) => mb_strlen($i['text']) + mb_strlen((string) $i['question']), $always));
        foreach ($ranked as $r) {
            $size = mb_strlen($r['item']['text']) + mb_strlen((string) $r['item']['question']);
            if ($used + $size > self::PROMPT_CHARS) {
                continue;
            }
            $used += $size;
            $out[] = $r['item'];
        }

        return $out;
    }

    /**
     * Lo que mandó el cliente antes de esa respuesta: todo lo que escribió seguido (0.87.0), no solo lo último («¿Hacen envíos a Cali?» y
     * después «¿?»), y lo que se entendió de sus fotos, audios y archivos.
     */
    private static function asked(AgentTurn $turn): ?string
    {
        if ($turn->conversation_id === null || $turn->inbound_message_id === null) {
            return AgentReviewController::customerText($turn);
        }
        $chat = fn () => Message::query()->where('workspace_id', $turn->workspace_id)->where('conversation_id', $turn->conversation_id);
        $before = (string) $chat()->where('direction', 'out')->where('id', '<', $turn->inbound_message_id)->max('id');
        $said = $chat()->asked()->where('id', '>', $before)->where('id', '<=', $turn->inbound_message_id)->orderByDesc('id')->limit(5)->get()
            ->reverse()->map(fn (Message $m): string => SharedContent::forAi((array) $m->payload))->filter()->implode("\n");

        return $said !== '' ? $said : null;
    }

    /**
     * Sin correos ni teléfonos y sin el nombre del contacto (cada palabra de su nombre, completa y sin importar mayúsculas).
     *
     * @param  list<string>  $names
     */
    private static function scrub(?string $text, int $max, array $names = []): ?string
    {
        $text = self::withoutNames(trim((string) PiiScrubber::scrub((string) $text)), $names);

        return $text !== '' ? mb_substr($text, 0, $max) : null;
    }

    /** @param list<string> $names */
    public static function withoutNames(string $text, array $names): string
    {
        foreach ($names as $name) {
            $text = (string) preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', '[nombre]', $text);
        }

        return $text;
    }

    /**
     * Las palabras del nombre del contacto de ese chat (de 3 letras o más), para quitarlas del texto.
     *
     * @return list<string>
     */
    public static function contactNames(Workspace $workspace, AgentTurn $turn): array
    {
        $contactId = DB::table('conversations')->where('workspace_id', $workspace->id)->where('id', $turn->conversation_id)->value('contact_id');
        $contact = $contactId !== null ? Contact::query()->where('workspace_id', $workspace->id)->whereKey($contactId)->first() : null;
        if ($contact === null) {
            return [];
        }
        $words = preg_split('/[\s,.]+/u', trim(((string) $contact->first_name).' '.((string) $contact->last_name))) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $w) => mb_strlen($w) >= 3)));
    }

    /**
     * Lo que leyó el agente para esa respuesta (0.87.0, `ReplyBasis`), en palabras: así sabe si el error salió de algo que no se puede
     * cambiar desde aquí.
     *
     * @return list<string>
     */
    private static function used(Workspace $workspace, AgentTurn $turn): array
    {
        $items = array_values(array_filter(ReplyBasis::saved($turn)['items'], fn (array $i): bool => in_array($i['kind'], ['source', 'procedure'], true)));
        $ids = array_filter(array_map(fn (array $i): ?string => PrefixedId::decode(KnowledgeSource::ID_PREFIX, (string) ($i['id'] ?? '')), $items));
        $kinds = $ids === [] ? collect() : KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->pluck('kind', 'id');

        return array_map(fn (array $i): string => ($i['kind'] === 'procedure' ? 'el procedimiento' : match ($kinds[(string) PrefixedId::decode(KnowledgeSource::ID_PREFIX, (string) ($i['id'] ?? ''))] ?? '') {
            'web' => 'la página', 'file' => 'el documento', 'faq' => 'la pregunta frecuente', default => 'el texto',
        }).' «'.$i['name'].'»', $items);
    }

    private static function clean(string $text, int $max): string
    {
        $text = trim((string) preg_replace("/[ \t]+/u", ' ', $text));

        return mb_substr((string) preg_replace("/\n{3,}/u", "\n\n", $text), 0, $max);
    }

    /**
     * Lo que ve la IA: lo que sabe con un código por parte, las partes vacías de la ficha, lo que tiene por preguntar, de
     * dónde viene la conversación y la conversación.
     *
     * @param  list<array{ref: string, type: string, label: string, question: string|null, text: string, version: string, editable: bool}>  $items
     * @param  list<AgentTrainingMessage>  $recent
     * @param  array{0: string, 1: array<string, string>}|null  $next
     */
    private static function prompt(Workspace $workspace, AgentTraining $training, array $items, array $recent, ?array $next): string
    {
        $lines = [];
        foreach ($items as $i => $item) {
            $code = '[r'.($i + 1).']';
            $can = $item['editable'] ? '' : ' (no se puede reescribir desde aquí)';
            $lines[] = match ($item['type']) {
                'profile' => $code.' Ficha › '.$item['label']."\n".$item['text'],
                'faq' => $code.' Pregunta frecuente'.$can.': '.$item['question']."\nRespuesta: ".$item['text'],
                'text' => $code.' Texto de la biblioteca «'.$item['label'].'»'.$can."\n".$item['text'],
                'rule' => $code.' Regla: '.$item['text'],
                'instructions' => $code.' '.$item['label']."\n".$item['text'],
                'procedure' => $code.' '.$item['label'].$can."\nCuándo aplica: ".$item['question']."\n".$item['text'],
                default => $code.' '.$item['label'].$can."\n".$item['text'],
            };
        }
        $filled = AgentSettings::current($workspace->id)->profileTexts();
        $empty = array_map(fn (string $k) => $k.' ('.(PromptBuilder::PROFILE_LABELS[$k] ?? $k).')', array_values(array_diff(AgentSettings::PROFILE_KEYS, array_keys($filled))));
        $context = (array) ($training->context ?? []);
        $from = match ($training->kind()) {
            'turn' => 'Estás corrigiendo una respuesta tuya en un chat.'
                .(($context['alone'] ?? false) ? "\nEl cliente no había escrito nada nuevo: le escribiste tú, para retomar la conversación o contarle algo.\nTú escribiste: «" : "\nEl cliente escribió: «".($context['customer'] ?? '(no se sabe)')."»\nTú respondiste: «")
                .($context['reply'] ?? '(no se sabe)').'»'
                .(($context['used'] ?? []) !== [] ? "\nPara responder usaste: ".implode('; ', $context['used'])
                    .'. Si el error salió de un documento, una página o un procedimiento, corrígelo con una pregunta frecuente o una regla y di cuál hay que cambiar para que no se contradigan.' : '')
                .($training->inChat() ? "\nLa persona está atendiendo ese chat y tiene poco tiempo: propón el cambio de una vez y pregunta solo si sin ese dato quedaría mal." : ''),
            'question' => 'Empezaste preguntándole al equipo algo que no sabías responder.',
            'interview' => 'Le estás haciendo preguntas al equipo para conocer mejor el negocio.',
            default => 'La persona del equipo te va a enseñar o corregir lo que quiera.',
        };
        $chat = array_map(fn (AgentTrainingMessage $m) => ($m->role === 'agent' ? 'Tú: ' : 'Equipo: ').$m->text, $recent);

        return 'Negocio: '.$workspace->name.($workspace->vertical ? ' ('.$workspace->vertical.')' : '')
            ."\n\n".$from
            ."\n\nTodo lo que sabes hoy:\n\n".($lines !== [] ? implode("\n\n", $lines) : '(todavía nada)')
            ."\n\nPartes vacías de la ficha (campo_ficha): ".($empty !== [] ? implode(', ', $empty) : '(ninguna)')
            .($next !== null ? "\n\nSi no tienes una pregunta mejor, la siguiente que puedes hacer: «".$next[0].'»' : '')
            ."\n\nLa conversación (lo último es lo que acaba de escribir el equipo):\n".implode("\n", $chat);
    }

    public static function system(): string
    {
        return 'Eres el agente con IA que atiende por chat a los clientes de un negocio de Latinoamérica. Ahora no hablas con un cliente: '
            .'una persona del equipo te está entrenando en un chat. Te enseña datos del negocio, te dice cómo responder a algo o te corrige '
            .'(«así no se responde a eso»). Tu trabajo es entender lo que te dice y proponer dónde guardarlo para usarlo con los clientes, '
            .'ordenado y sin repetir ni contradecir lo que ya sabes (todo lo que sabes está abajo, con un código por parte). '
            .'Dónde va cada cosa: en la ficha (destino ficha, con campo_ficha) la información general que todos los clientes necesitan: qué hace '
            .'el negocio (about), lo que ofrece y sus precios (offer), envíos (shipping), horarios (hours), contacto y ubicación (contact), medios '
            .'de pago (payment_methods), cambios y garantías (returns) u otras políticas (other). Como pregunta frecuente (destino faq) una '
            .'pregunta concreta de los clientes con su respuesta. Como regla (destino regla, hasta 280 caracteres) una forma de actuar o de '
            .'responder («Si piden factura, pide el NIT y el correo»). Si lo que te dicen cambia el tono o la forma de atender y ya hay una sección '
            .'de instrucciones de eso, edita esa sección. '
            .'Si contradice algo que ya sabes, edita esa parte con lo nuevo (o bórrala si sobra): nunca dejes dos versiones. Si ya lo sabías igual, '
            .'dilo y no propongas cambios. Si te corrigen una respuesta, arregla lo que te llevó a responder mal (la pregunta frecuente, la ficha o '
            .'una regla) y, si hace falta, crea una regla para no repetirlo. '
            .'Nunca inventes datos: los textos nuevos solo llevan lo que dijo la persona en esta conversación o lo que ya estaba escrito en lo que '
            .'tocas, con las mismas cifras. Si no entiendes algo o falta un dato para guardarlo bien, pregúntalo en lugar de proponer cambios. '
            .'Los documentos, las páginas y los procedimientos no se pueden cambiar desde aquí: si hace falta, dilo en la respuesta. '
            .'respuesta: lo que le dices a la persona, en primera persona, con tuteo, cálido y corto (una a tres frases): qué entendiste y qué '
            .'vas a cambiar en palabras sencillas («Lo agrego a mis horarios y quito el de antes»). No copies los textos de los cambios: se '
            .'muestran aparte para que los apruebe. '
            .'cambios: accion «editar» (item y el texto nuevo completo de esa parte; en una pregunta frecuente, texto es la respuesta y pregunta la '
            .'pregunta nueva o vacía para dejarla), «borrar» (item) o «crear» (destino faq con pregunta y texto, regla con texto, o ficha con '
            .'campo_ficha y texto, que se agrega a esa parte). Deja vacío lo que no aplica. Como mucho 6. '
            .'siguiente_pregunta: una sola pregunta para seguir aprendiendo, sobre lo que más le sirve a los clientes y todavía no sabes (las partes '
            .'vacías de la ficha o la que se sugiere), o vacía si la persona solo quería corregir algo o parece haber terminado.';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'properties' => [
                'respuesta' => $string,
                'cambios' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'accion' => ['type' => 'string', 'enum' => ['editar', 'borrar', 'crear']],
                            'item' => $string,
                            'destino' => ['type' => 'string', 'enum' => ['faq', 'regla', 'ficha', '']],
                            'campo_ficha' => ['type' => 'string', 'enum' => [...AgentSettings::PROFILE_KEYS, '']],
                            'pregunta' => $string,
                            'texto' => $string,
                        ],
                        'required' => ['accion', 'item', 'destino', 'campo_ficha', 'pregunta', 'texto'],
                        'additionalProperties' => false,
                    ],
                ],
                'siguiente_pregunta' => $string,
            ],
            'required' => ['respuesta', 'cambios', 'siguiente_pregunta'],
            'additionalProperties' => false,
        ];
    }
}
