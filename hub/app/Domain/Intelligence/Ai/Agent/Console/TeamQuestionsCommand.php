<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Actions\ExpireTeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Cada minuto (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): las preguntas del agente al equipo que nadie contestó a tiempo
 * pasan el chat a una persona (`ExpireTeamQuestion`). Y las respuestas que siguen sin decirse mucho después de lo que espera
 * `TellTeamAnswer` (la cola perdió su trabajo) le quedan a una persona: el cliente está esperando.
 */
final class TeamQuestionsCommand extends Command
{
    protected $signature = 'igr:agent:team-questions';

    protected $description = 'Pasa a una persona los chats en los que el equipo no contestó a tiempo lo que preguntó la IA';

    private const BATCH = 200;

    public function handle(CurrentWorkspace $current, ExpireTeamQuestion $expire): int
    {
        $done = [];
        $due = TeamQuestion::withoutWorkspaceScope()->where('status', 'pending')->where('due_at', '<=', now())->orderBy('due_at')->limit(self::BATCH)->get();
        $this->each($current, $due, function (TeamQuestion $question) use ($expire, &$done): void {
            $result = $expire->handle($question);
            $done[$result] = ($done[$result] ?? 0) + 1;
        });
        $lost = TeamQuestion::withoutWorkspaceScope()->where('status', 'answered')->whereNull('outcome')
            ->where('answered_at', '<=', now()->subSeconds(TellTeamAnswer::GIVE_UP_SECONDS + 120))->orderBy('answered_at')->limit(self::BATCH)->get()->unique('conversation_id');
        $this->each($current, $lost, function (TeamQuestion $question) use (&$done): void {
            TeamQuestions::settle($question->conversation_id);
            $chat = Conversation::query()->find($question->conversation_id);
            $chat !== null ? TellTeamAnswer::leave($chat, 'ai') : $question->forceFill(['outcome' => 'closed'])->save();
            $done['left'] = ($done['left'] ?? 0) + 1;
        });
        $this->line('Preguntas al equipo: '.json_encode($done));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, TeamQuestion>  $questions
     * @param  \Closure(TeamQuestion): void  $do
     */
    private function each(CurrentWorkspace $current, Collection $questions, \Closure $do): void
    {
        foreach ($questions->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($rows, $do): void {
                foreach ($rows as $question) {
                    try {
                        $do($question);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
    }
}
