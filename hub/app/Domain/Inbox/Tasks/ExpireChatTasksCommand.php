<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cada 5 minutos (0.79.0): cierra las acciones del chat que nadie respondió en 2 horas y las que llevan 24 horas. Si la
 * persona sí respondió y el paso siguiente se quedó en el camino, lo vuelve a encolar en vez de decir que no respondió.
 */
final class ExpireChatTasksCommand extends Command
{
    protected $signature = 'igr:inbox:tasks {--limit=500}';

    protected $description = 'Cierra las acciones del chat que la persona no respondió';

    public function handle(CurrentWorkspace $current, EndChatTask $end): int
    {
        $count = 0;
        $due = DB::table('chat_tasks')->where('status', 'running')->where('expires_at', '<=', now())->orderBy('expires_at')
            ->limit(max(1, (int) $this->option('limit')))->get(['id', 'workspace_id']);
        foreach ($due->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($rows, $end, &$count): void {
                foreach ($rows as $row) {
                    try {
                        $task = ChatTask::query()->whereKey((string) $row->id)->first();
                        if ($task === null || ! $task->isRunning() || $task->expires_at === null || $task->expires_at->isFuture()) {
                            continue;
                        }
                        $late = ChatTasks::endsAt($task)->isPast();
                        $stuck = $late ? null : self::unanswered($task);
                        if ($stuck !== null) {
                            AdvanceChatTask::dispatch($task->workspace_id, $task->conversation_id, $stuck->id);

                            continue;
                        }
                        $count += $end->handle($task, $late ? 'too_long' : 'no_answer') ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
        $this->info(__(':count acciones del chat cerradas.', ['count' => $count]));

        return self::SUCCESS;
    }

    /** Lo último que respondió y nadie ha leído, o null. */
    private static function unanswered(ChatTask $task): ?Message
    {
        $conversation = Conversation::query()->find($task->conversation_id);
        if ($conversation === null) {
            return null;
        }

        return Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')
            ->when($task->last_inbound_id !== null, fn ($q) => $q->where('id', '>', $task->last_inbound_id))
            ->orderByDesc('id')->limit(5)->get()->first(fn (Message $m) => ChatTaskInbound::mine($conversation, $m));
    }
}
