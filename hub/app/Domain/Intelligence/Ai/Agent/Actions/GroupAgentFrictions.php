<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Data\FrictionSignal;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionTheme;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionSignals;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionSlots;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/**
 * «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6): de madrugada junta los chats en los que el agente se quedó sin respuesta por
 * lo mismo y los deja en la lista de preguntas que ya existe (`AgentQuestion`), no en otra.
 *
 * 1. Lo que dice lo mismo que una pregunta que ya está (esperando, contestada o descartada) se le suma por palabras, sin IA.
 * 2. Lo demás lo junta la IA y le pone un nombre corto (`AskFrictionThemes`), una vez por noche y solo si hay algo nuevo. Un asunto que ya existe
 *    conserva su nombre y su pregunta.
 * 3. Sin IA (apagada, sin saldo o por el tope del día), junta por las mismas palabras: menos fino, y nunca mezcla dos asuntos.
 *
 * **La cuenta la hace el código** (`AgentFrictions`): aquí solo se deja en cada turno por qué fue. Una pregunta nueva sale con
 * `AgentFrictions::MIN` chats distintos; lo que no llega espera a la noche siguiente. Al final queda lista la respuesta del equipo
 * (`PrepareFrictionAnswers`). No le escribe a nadie ni enseña nada: eso lo decide una persona.
 */
final class GroupAgentFrictions
{
    /** Preguntas nuevas por noche y las que pueden estar esperando: el dueño contesta de a poco. */
    public const MAX_NEW = 5;

    public const MAX_PENDING = 8;

    /** Lo que se le muestra a la IA de lo que ya tiene: suficiente para no repetir un asunto. */
    private const MAX_THEMES = 60;

    /** Cuánto se espera a la IA por noche, con sus reintentos: lo que junta se guarda al final y el trabajo se corta a los 300 segundos. */
    private const AI_SECONDS = 180;

    public function __construct(private readonly AskFrictionThemes $ask, private readonly PrepareFrictionAnswers $prepare) {}

    public function handle(Workspace $workspace): void
    {
        $floor = now()->subDays(AgentFrictions::DAYS);
        $from = Cache::get(self::fromKey($workspace->id));
        $since = is_numeric($from) && (int) $from > $floor->getTimestamp() ? now()->setTimestamp((int) $from) : $floor;
        $started = now();
        Cache::forever(self::lastRunKey($workspace->id), $started->getTimestamp());

        FrictionSlots::mark($workspace->id, $since);
        ['signals' => $signals, 'nothing' => $nothing, 'all' => $all] = FrictionSignals::collect($workspace->id, $since);
        FrictionSignals::link($nothing, FrictionSignals::NOTHING);

        $questions = $this->existing($workspace->id);
        $judged = [];
        $left = $this->join($questions, $signals);
        // Solo si hay algo nuevo: lo que ya vio y no juntó no se vuelve a pagar.
        if (array_filter($left, fn (FrictionSignal $s): bool => $s->fresh) !== []) {
            $unseen = $this->ask->available($workspace->id) ? $this->withAi($workspace, $questions, $left, $judged) : $left;
            if ($unseen !== []) {
                // Lo que la IA no alcanzó a ver puede ser de lo que acaba de juntar.
                $this->byWords($workspace->id, count($unseen) < count($left) ? $this->join($this->existing($workspace->id), $unseen) : $unseen);
                $all = false;
            }
        }
        // Lo que no alcanzó a verse se lee otra vez mañana; con margen, por lo que quedó a medias mientras corría.
        Cache::forever(self::fromKey($workspace->id), $all ? $started->subHours(2)->getTimestamp() : $since->getTimestamp());

        $this->prepare->handle($workspace, $judged);
    }

    /** ¿Ya le toca? De madrugada en la hora del negocio, una vez por noche y si algo pasó en los últimos días. */
    public static function due(Workspace $workspace): bool
    {
        $hour = (int) now()->setTimezone($workspace->timezone ?: 'America/Bogota')->format('G');
        if ($hour < 3 || $hour >= 6) {
            return false;
        }
        $last = Cache::get(self::lastRunKey($workspace->id));

        return (! is_numeric($last) || (int) $last <= now()->subHours(20)->getTimestamp())
            && AgentTurn::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('created_at', '>=', now()->subDays(AgentFrictions::DAYS))->exists();
    }

    public static function lastRunKey(string $workspaceId): string
    {
        return 'igr-agent:frictions:last:'.$workspaceId;
    }

    /** Desde cuándo faltan turnos por mirar. */
    private static function fromKey(string $workspaceId): string
    {
        return 'igr-agent:frictions:from:'.$workspaceId;
    }

    /**
     * Las preguntas con las que se compara: las que esperan respuesta y las que ya contestó o descartó, para no volver a preguntarlas.
     *
     * @return array<string, AgentQuestion> por id, primero las que esperan
     */
    private function existing(string $workspaceId): array
    {
        return AgentQuestion::query()->where('workspace_id', $workspaceId)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('updated_at', '>=', now()->subDays(180)))
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'answered' THEN 1 ELSE 2 END")->orderByDesc('id')->limit(300)->get()
            ->filter(fn (AgentQuestion $q): bool => $q->kind !== 'behavior')->keyBy('id')->all();
    }

    /**
     * Suma por palabras a la pregunta que ya existe. Devuelve lo que no es de ninguna.
     *
     * @param  array<string, AgentQuestion>  $questions
     * @param  list<FrictionSignal>  $signals
     * @return list<FrictionSignal>
     */
    private function join(array $questions, array $signals): array
    {
        if ($questions === [] || $signals === []) {
            return $signals;
        }
        // El turno del que ya salió una pregunta es de esa pregunta, aunque las palabras no se parezcan.
        $source = [];
        $words = [];
        foreach ($questions as $id => $question) {
            foreach ((array) ($question->refs['turns'] ?? []) as $turn) {
                $source[(string) $turn] ??= (string) $id;
            }
            $words[$id] = FrictionTheme::of($question)->words();
        }
        $linked = [];
        $left = [];
        foreach ($signals as $signal) {
            $id = $source[$signal->turn] ?? ($signal->sure ? FrictionWords::closest($signal->texts(), $words) : null);
            if ($id === null) {
                $left[] = $signal;
            } else {
                $linked[$id][] = $signal;
            }
        }
        foreach ($linked as $id => $own) {
            $this->add($questions[$id], $own);
        }

        return $left;
    }

    /**
     * La IA junta por asunto lo que queda, en lotes: los asuntos que encuentra en uno se le muestran en el siguiente.
     *
     * @param  array<string, AgentQuestion>  $questions
     * @param  list<FrictionSignal>  $signals
     * @param  array<string, bool>  $judged  por turno, si lo que respondió el equipo contesta la pregunta
     * @return list<FrictionSignal> lo que la IA no alcanzó a ver
     */
    private function withAi(Workspace $workspace, array $questions, array $signals, array &$judged): array
    {
        // Primero lo nuevo: si no alcanza la noche, lo que ya esperaba sigue esperando.
        usort($signals, fn (FrictionSignal $a, FrictionSignal $b): int => [$b->fresh, $b->turn] <=> [$a->fresh, $a->turn]);
        $themes = [];
        foreach (array_slice($questions, 0, self::MAX_THEMES) as $question) {
            $themes['t'.(count($themes) + 1)] = FrictionTheme::of($question);
        }
        $unseen = [];
        $new = 0;
        $until = now()->addSeconds(self::AI_SECONDS);
        foreach (array_chunk($signals, max(10, (int) config('igr-ai.frictions.batch', 80))) as $i => $batch) {
            // En el orden en que pasaron: así se entienden los que siguen a otro.
            usort($batch, fn (FrictionSignal $a, FrictionSignal $b): int => $a->turn <=> $b->turn);
            $seconds = now()->diffInSeconds($until);
            $answer = $unseen === [] && $i < (int) config('igr-ai.frictions.batches', 6) && $seconds > 0
                ? AiDeadline::within($seconds, fn (): ?array => $this->ask->handle($workspace, $themes, $batch)) : null;
            if ($answer === null) {
                array_push($unseen, ...$batch);

                continue;
            }
            foreach ($answer['found'] as ['code' => $code, 'theme' => $found, 'answered' => $answered]) {
                // Si propuso como nuevo algo que ya estaba, se suma a ese.
                $code = isset($themes[$code]) ? $code
                    : FrictionWords::closest(array_values(array_filter([$found->name, $found->situation])), array_map(fn (FrictionTheme $t): array => $t->words(), $themes));
                if ($code === null) {
                    $themes['n'.(++$new)] = $found;
                } else {
                    $themes[$code]->add($found->signals);
                    $themes[$code]->name = $themes[$code]->name !== '' ? $themes[$code]->name : $found->name;
                }
                foreach ($found->signals as $signal) {
                    $judged[$signal->turn] = in_array($signal->turn, $answered, true);
                }
            }
            FrictionSignals::link($answer['nothing'], FrictionSignals::NOTHING);
            FrictionSignals::link($answer['left'], FrictionSignals::WAITING);
        }
        foreach ($this->keep($workspace->id, array_values($themes)) as $waits) {
            FrictionSignals::link($waits->turns(), FrictionSignals::WAITING);
        }

        return $unseen;
    }

    /**
     * Sin IA: las mismas palabras que la pregunta que más se repite, comparando siempre con esa y no en cadena, para que un asunto no se vaya
     * corriendo hacia otro. Lo que no se junta queda sin marcar: cuando vuelva la IA, lo mira ella.
     *
     * @param  list<FrictionSignal>  $signals
     */
    private function byWords(string $workspaceId, array $signals): void
    {
        $sets = [];
        $seeds = [];
        foreach ($signals as $i => $signal) {
            $texts = $signal->sure ? $signal->texts() : [];
            if ($texts === []) {
                continue;
            }
            $sets[$i] = array_map(FrictionWords::stems(...), $texts);
            $seed = $sets[$i][0];
            sort($seed);
            $key = implode(' ', $seed);
            $seeds[$key] = ['words' => $seed, 'chats' => [$signal->chat => true] + ($seeds[$key]['chats'] ?? [])];
        }
        uksort($seeds, fn (string $a, string $b): int => [count($seeds[$b]['chats']), count($seeds[$a]['words']), $a] <=> [count($seeds[$a]['chats']), count($seeds[$b]['words']), $b]);
        $themes = [];
        $used = [];
        foreach ($seeds as $seed) {
            $own = [];
            foreach ($sets as $i => $texts) {
                if (! isset($used[$i]) && array_filter($texts, fn (array $stems): bool => FrictionWords::match($seed['words'], $stems)) !== []) {
                    $own[$i] = $signals[$i];
                }
            }
            if (FrictionTheme::count($own) >= AgentFrictions::MIN) {
                $used += $own;
                $themes[] = $theme = new FrictionTheme;
                $theme->add(array_values($own));
            }
        }
        $this->keep($workspaceId, $themes);
    }

    /**
     * Guarda lo que se juntó: se suma a la pregunta que ya existe o, con suficientes chats, crea la suya.
     *
     * @param  list<FrictionTheme>  $themes
     * @return list<FrictionTheme> los que todavía no tienen pregunta
     */
    private function keep(string $workspaceId, array $themes): array
    {
        $new = [];
        foreach ($themes as $theme) {
            if ($theme->question === null) {
                $new[] = $theme;
            } elseif ($theme->signals !== []) {
                $this->add($theme->question, $theme->signals, $theme->name);
            }
        }
        usort($new, fn (FrictionTheme $a, FrictionTheme $b): int => $b->chats() <=> $a->chats());
        $room = $new === [] ? 0 : min(self::MAX_NEW, self::MAX_PENDING - AgentQuestion::query()->where('workspace_id', $workspaceId)->where('status', 'pending')->where('origin', 'friction')->count());
        $waits = [];
        foreach ($new as $theme) {
            if ($room > 0 && $theme->chats() >= AgentFrictions::MIN && $this->create($workspaceId, $theme)) {
                $room--;
            } else {
                $waits[] = $theme;
            }
        }

        return $waits;
    }

    private function create(string $workspaceId, FrictionTheme $theme): bool
    {
        $situation = $theme->label();
        $text = $theme->text !== '' ? $theme->text : ($situation !== '' ? (string) __('Varios clientes preguntaron «:q». ¿Qué les respondo?', ['q' => mb_substr($situation, 0, 220)]) : '');
        if ($text === '') {
            return false;
        }
        $hash = AgentLessons::hash($text);
        $question = AgentQuestion::query()->where('workspace_id', $workspaceId)->where('question_hash', $hash)->first();
        if ($question === null) {
            // En la ficha solo si esa parte está vacía: lo que ya dice no se mezcla con otra respuesta.
            $taken = str_starts_with($theme->target, 'profile:') && isset(AgentSettings::current($workspaceId)->profileTexts()[substr($theme->target, 8)]);
            try {
                $question = AgentQuestion::query()->create([
                    'workspace_id' => $workspaceId, 'question' => $text, 'kind' => 'unknown', 'target' => $taken ? 'faq' : $theme->target, 'context' => $situation !== '' ? ['situation' => $situation] : null,
                    'status' => 'pending', 'refs' => [], 'asks' => 1, 'origin' => 'friction', 'question_hash' => $hash,
                ]);
            } catch (UniqueConstraintViolationException) {
                return false;
            }
        }
        $this->add($question, $theme->signals, $theme->name);

        return true;
    }

    /**
     * Suma esos chats a la pregunta: el nombre se pone una vez y no cambia, y se guardan unos ejemplos de cómo lo preguntaron.
     *
     * @param  list<FrictionSignal>  $signals
     */
    private function add(AgentQuestion $question, array $signals, string $name = ''): void
    {
        FrictionSignals::link(array_map(fn (FrictionSignal $s): string => $s->turn, $signals), $question->id);
        $question->theme = ((string) $question->theme) !== '' ? $question->theme : ($name !== '' ? $name : null);
        $hashes = array_values(array_filter(array_unique(array_map(fn (FrictionSignal $s): ?string => $s->gap, $signals))));
        $gaps = $hashes === [] ? [] : KnowledgeGap::query()->where('workspace_id', $question->workspace_id)->whereIn('question_hash', $hashes)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        if ($question->status === 'pending') {
            $samples = $question->textsOf('samples');
            foreach ($signals as $signal) {
                if (FrictionWords::stems($signal->asks) !== [] && ! in_array($signal->asks, $samples, true)) {
                    $samples[$signal->turn] = mb_substr($signal->asks, 0, 200);
                }
            }
            $question->keepTexts('samples', $samples);
            $question->refs = ['gaps' => array_values(array_unique([...(array) ($question->refs['gaps'] ?? []), ...$gaps]))] + (array) ($question->refs ?? []);
        } elseif ($gaps !== []) {
            // Lo que ya contestó o descartó cubre también lo que buscó y no encontró después.
            KnowledgeGap::query()->where('workspace_id', $question->workspace_id)->whereIn('id', $gaps)->where('status', 'open')
                ->update(['status' => $question->status, 'source_id' => $question->saved_as === 'faq' ? $question->result_id : null]);
        }
        $question->save();
    }
}
