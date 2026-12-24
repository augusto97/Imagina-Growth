<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\ScheduledMessages;
use App\Domain\Inbox\Actions\SendToChats;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Recuérdame» y «Enviar más tarde» (0.32.0, C7): cada minuto dispara los recordatorios vencidos y manda los mensajes
 * programados (también los que quedaron `sending` con el alquiler vencido: un proceso que murió). Cada uno se toma con un
 * `UPDATE` condicionado y sale con la clave del despachador `inbox:{conversación}:sched-{id}`: correrlo dos veces (o
 * a la vez en dos servidores) nunca manda dos veces. También retoma las respuestas rápidas a varios chats que se quedaron a
 * medias (0.88.0, `SendToChats::recover`).
 */
final class InboxLaterCommand extends Command
{
    protected $signature = 'igr:inbox:later {--limit=200}';

    protected $description = 'Dispara los recordatorios y envía los mensajes programados de la bandeja';

    public function handle(CurrentWorkspace $current, ChatReminders $reminders, ScheduledMessages $scheduled, SendToChats $sends): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = now();
        $fired = 0;
        $sent = 0;

        $due = DB::table('inbox_reminders')->where('status', 'pending')->where('remind_at', '<=', $now)
            ->orderBy('remind_at')->limit($limit)->get(['id', 'workspace_id']);
        foreach ($due->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, fn () => $reminders->together($workspace, function () use ($rows, $reminders, $workspace, &$fired): void {
                foreach ($rows as $row) {
                    try {
                        $fired += $reminders->fire($workspace, (string) $row->id) ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            }));
        }

        $messages = DB::table('inbox_scheduled_messages')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'scheduled')->where('send_at', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<', $now)))
            ->orderBy('send_at')->limit($limit)->get(['id', 'workspace_id']);
        foreach ($messages->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($rows, $scheduled, $workspace, &$sent): void {
                foreach ($rows as $row) {
                    if (! $scheduled->claim((string) $row->id)) {
                        continue;
                    }
                    try {
                        $result = $scheduled->deliver($workspace, (string) $row->id);
                        $sent += in_array($result['status'], ['queued', 'duplicate'], true) ? 1 : 0;
                    } catch (Throwable $e) {
                        // Queda `sending` con su alquiler: el siguiente minuto lo retoma con la misma clave.
                        report($e);
                    }
                }
            });
        }

        // Una respuesta rápida a varios chats que no siguió a la hora que le tocaba (0.88.0): un proceso que murió.
        $stuck = DB::table('inbox_bulk_sends')->whereIn('status', [BulkSend::RUNNING, BulkSend::STOPPED])->where('next_at', '<=', $now)
            ->orderBy('next_at')->limit($limit)->get(['id', 'workspace_id']);
        foreach ($stuck->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($rows, $sends): void {
                foreach ($rows as $row) {
                    try {
                        $sends->recover(BulkSend::query()->findOrFail((string) $row->id));
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }

        $this->info(__(':fired recordatorios y :sent mensajes programados.', ['fired' => $fired, 'sent' => $sent]));

        return self::SUCCESS;
    }
}
