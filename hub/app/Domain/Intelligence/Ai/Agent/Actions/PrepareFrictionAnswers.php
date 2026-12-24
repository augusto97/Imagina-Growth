<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionReplies;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionSignals;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Deja lista la respuesta de lo que más frena al agente (0.89.0, docs/diseno/se-mantiene-solo.md §6), de noche: lo que respondió el equipo en
 * esos chats, **tal cual lo escribió** y solo si todos dijeron lo mismo (`FrictionReplies`). Lo que alguien ya le enseñó por otro lado deja de
 * preguntarlo. La IA no redacta nada aquí.
 */
final class PrepareFrictionAnswers
{
    /** Chats que se leen por pregunta, los más nuevos: bastan para saber qué responde el equipo. */
    private const READ = 40;

    /** Días que se espera a que el equipo responda un chat. */
    private const WAIT_DAYS = 3;

    public function __construct(private readonly AnswerAgentQuestion $answers) {}

    /** @param array<string, bool> $judged por turno, si lo que respondió el equipo contesta la pregunta (lo dijo la IA) */
    public function handle(Workspace $workspace, array $judged = []): void
    {
        $pending = AgentQuestion::query()->where('workspace_id', $workspace->id)->where('status', 'pending')->get()->keyBy('id');
        $turns = $pending->isEmpty() ? collect() : AgentTurn::query()->where('workspace_id', $workspace->id)->whereIn('friction_id', $pending->keys()->all())->where('created_at', '>=', now()->subDays(AgentFrictions::DAYS))
            ->orderByDesc('id')->limit(1000)->get(['id', 'workspace_id', 'conversation_id', 'inbound_message_id', 'status', 'friction_id', 'created_at']);
        if ($turns->isEmpty()) {
            return;
        }
        $fresh = self::recent($workspace->id, $pending);
        $faqs = KnowledgeSource::query()->where('workspace_id', $workspace->id)->where('kind', 'faq')->where('created_at', '>=', $turns->min('created_at'))->orderByDesc('id')->limit(200)->get();
        foreach ($turns->groupBy('friction_id') as $id => $own) {
            $question = $pending->get((string) $id);
            if ($question === null) {
                continue;
            }
            $asked = FrictionSignals::asked($workspace->id, $own->take(self::READ));
            $known = self::known($question, $faqs, $asked, (string) $own->max('created_at'));
            if ($known !== null) {
                $this->answers->markAnswered($workspace, $question, (string) $known->body, 'faq', $known->id, $known->created_by, $known->created_at);
            } else {
                self::replies($question, $own->take(self::READ), $asked, $judged, $fresh);
            }
        }
    }

    /**
     * De los chats cuya respuesta se guardó, los que siguen en la cuenta: lo que el equipo decía antes no compite con lo que dice ahora, y «3 veces»
     * nunca pasa de los chats que se muestran.
     *
     * @param  Collection<string, AgentQuestion>  $pending
     * @return array<string, int> por turno
     */
    private static function recent(string $workspaceId, Collection $pending): array
    {
        $ids = array_merge(...array_values($pending->map(fn (AgentQuestion $q): array => array_keys($q->textsOf('replies')))->all()));

        return $ids === [] ? [] : AgentTurn::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->where('created_at', '>=', now()->subDays(AgentFrictions::DAYS))->pluck('id')->flip()->all();
    }

    /**
     * Ya se lo enseñaron después del último chat, porque el equipo lo contestó y lo guardó o porque alguien lo agregó a lo que sabe: se mide
     * desde ahí.
     *
     * @param  Collection<int, KnowledgeSource>  $faqs
     * @param  array<string, list<TeamQuestion>>  $asked
     */
    private static function known(AgentQuestion $question, Collection $faqs, array $asked, string $latest): ?KnowledgeSource
    {
        $taught = array_map(fn (TeamQuestion $q): ?string => $q->learned === 'saved' ? $q->learned_id : null, array_merge(...array_values($asked)));
        $words = ['x' => FrictionWords::forms($question->situation(), (string) $question->theme, $question->question)];

        return $faqs->first(fn (KnowledgeSource $f): bool => $f->created_at !== null && $f->created_at->gte($latest)
            && (in_array($f->publicId(), $taught, true) || FrictionWords::closest([(string) $f->question], $words) !== null));
    }

    /**
     * @param  Collection<int, AgentTurn>  $turns
     * @param  array<string, list<TeamQuestion>>  $asked
     * @param  array<string, bool>  $judged
     * @param  array<string, int>  $fresh
     */
    private static function replies(AgentQuestion $question, Collection $turns, array $asked, array $judged, array $fresh): void
    {
        $had = $question->textsOf('replies');
        $replies = array_intersect_key($had, $fresh);
        $looked = array_fill_keys(array_map('strval', (array) ($question->refs['looked'] ?? [])), true);
        $before = [$had, $looked];
        $about = implode(' ', [$question->question, $question->situation(), (string) $question->theme]);
        $names = null;
        foreach ($turns as $turn) {
            if (isset($replies[$turn->id]) || isset($looked[$turn->id])) {
                continue;
            }
            $names ??= FrictionSignals::names($turns->pluck('conversation_id'));
            $own = $asked[$turn->id] ?? [];
            $text = FrictionSignals::team($turn, $own, $names[(string) $turn->conversation_id] ?? []);
            if ($text !== '' && ($judged[$turn->id] ?? ($own !== [] || FrictionReplies::answers($text, $about)))) {
                $replies[$turn->id] = $text;
            } elseif ($text !== '' || $turn->created_at?->lt(now()->subDays(self::WAIT_DAYS)) === true) {
                // No la contestaba, o ya nadie la va a contestar: no se vuelve a leer.
                $looked[$turn->id] = true;
            }
        }
        if ([$replies, $looked] === $before) {
            return;
        }
        $question->keepTexts('replies', $replies);
        $question->refs = ['looked' => array_slice(array_map('strval', array_keys($looked)), -2 * self::READ)] + (array) ($question->refs ?? []);
        $question->suggestFromReplies();
        $question->save();
    }
}
