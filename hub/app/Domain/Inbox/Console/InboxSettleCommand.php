<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Inbox\Support\NothingToAnswer;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Saca de «Necesitan a una persona» los chats en los que el cliente solo se despidió (0.96.3, `NothingToAnswer::leftover`): los que quedaron así antes de
 * actualizar y los que se escapen. Cada 10 minutos, sin IA, y cada mensaje se mira una sola vez.
 */
final class InboxSettleCommand extends Command
{
    /** Hasta cuándo se mira hacia atrás: lo mismo que lee `ChatRound`. */
    private const DAYS = 7;

    /** Lo que acaba de llegar todavía lo está leyendo la IA. */
    private const SETTLED_MINUTES = 10;

    protected $signature = 'igr:inbox:settle {--limit=500}';

    protected $description = 'Quita de los chats que esperan a una persona los que solo se despidieron';

    public function handle(CurrentWorkspace $current): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $settled = 0;
        $waiting = DB::table('conversations')->where('status', 'open')->whereBetween('last_inbound_at', [now()->subDays(self::DAYS), now()->subMinutes(self::SETTLED_MINUTES)])
            ->where(fn ($q) => $q->whereNotNull('awaiting_since')->orWhere(fn ($q) => $q->where('ai_hold', 'handoff')->whereIn('handoff_reason', NothingToAnswer::FAILURES)));
        foreach (Workspace::query()->whereIn('id', (clone $waiting)->distinct()->select('workspace_id'))->get() as $workspace) {
            try {
                $settled += $current->run($workspace, fn (): int => $this->settle($workspace, array_values(array_map('strval',
                    (clone $waiting)->where('workspace_id', $workspace->id)->orderByDesc('last_inbound_at')->limit($limit)->pluck('id')->all()))));
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->info(__(':count chats dejaron de esperar: el cliente solo se despidió.', ['count' => $settled]));

        return self::SUCCESS;
    }

    /** @param  list<string>  $ids */
    private function settle(Workspace $workspace, array $ids): int
    {
        $settled = 0;
        foreach (Conversation::query()->whereKey($ids)->get() as $chat) {
            $last = NothingToAnswer::last($chat);
            if ($last !== null && Cache::add(RedisKey::for($workspace->id, 'inbox:settle:'.$last->id), 1, now()->addDays(self::DAYS + 1))) {
                $settled += NothingToAnswer::leftover($workspace, $chat, $last) ? 1 : 0;
            }
        }

        return $settled;
    }
}
