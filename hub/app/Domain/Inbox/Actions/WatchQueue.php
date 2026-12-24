<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\QueueWatch;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Avísame» de la pestaña «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5): a quien lo pidió se le avisa cuando haya tantos clientes
 * esperando más de tantos minutos, con la misma regla de la lista (`WaitingChats`), dentro del horario de atención y como mucho una vez
 * por hora. Apagado de fábrica. Corre con el espacio de trabajo activo (`igr:inbox:queue-watch`).
 */
final class WatchQueue
{
    /** Como mucho un aviso en este rato, aunque la fila siga igual. */
    public const QUIET_MINUTES = 60;

    public function __construct(private readonly InboxPresence $presence) {}

    /** @return int personas avisadas */
    public function handle(Workspace $workspace): int
    {
        $now = CarbonImmutable::now();
        // Con un margen: la tarea corre cada 5 minutos y el aviso anterior quedó unos segundos después de su hora.
        $watches = QueueWatch::query()->where('workspace_id', $workspace->id)
            ->where(fn ($q) => $q->whereNull('notified_at')->orWhere('notified_at', '<=', $now->subMinutes(self::QUIET_MINUTES)->addMinute()))->get();
        if ($watches->isEmpty() || ! BusinessHours::isOpen($workspace, AgentAttention::teamHours($workspace, AgentSettings::current($workspace->id)), $now)) {
            return 0;
        }
        $roles = DB::table('workspace_user')->where('workspace_id', $workspace->id)->pluck('role', 'user_id')->all();
        $agents = AssignConversation::agents($workspace->id);
        $told = 0;
        $counts = [];
        foreach ($watches as $watch) {
            $role = WorkspaceRole::tryFrom((string) ($roles[$watch->user_id] ?? ''));
            if ($role?->can('viewAllContacts') !== true || $role->can('useInbox') !== true || count($agents) < 2) {
                // Ya no ve «Ahora» (cambió de rol o quedó sola): tampoco podría apagarlo.
                $watch->delete();

                continue;
            }
            [$count, $longest] = $counts[$watch->minutes] ??= $this->waiting($workspace, $watch->minutes, $now);
            if ($count < $watch->chats) {
                continue;
            }
            $watch->forceFill(['notified_at' => $now])->save();
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.queue_waiting', group: 'conversations',
                title: trans_choice('{1} Un cliente lleva más de :time esperando|[2,*] :count clientes llevan más de :time esperando', $count, ['time' => self::time($watch->minutes)]),
                body: __('El que más lleva, :time.', ['time' => self::time($longest)]).($this->presence->online($workspace->id, $agents) === [] ? ' '.__('Nadie de tu equipo está disponible.') : ''),
                path: 'bandeja?tab=ahora', dedupe: 'inbox-queue:'.$watch->id.':'.$now->getTimestamp(), userIds: [$watch->user_id],
            ));
            $told++;
        }

        return $told;
    }

    /** @return array{0: int, 1: int} cuántos llevan más de esos minutos y cuántos lleva el que más */
    private function waiting(Workspace $workspace, int $minutes, CarbonImmutable $now): array
    {
        $row = WaitingChats::longerThan(
            WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $workspace->id), WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id])),
            $now->subMinutes($minutes),
        )->selectRaw('COUNT(*) AS n, MIN('.WaitingChats::sinceSql().') AS since')->first();

        return [(int) ($row->n ?? 0), isset($row->since) ? (int) CarbonImmutable::parse((string) $row->since, 'UTC')->diffInMinutes($now, true) : 0];
    }

    /** «15 minutos», «1 hora», «2 horas» o «1 h 20 min». */
    private static function time(int $minutes): string
    {
        if ($minutes < 60) {
            return trans_choice('{1} 1 minuto|[0,*] :count minutos', $minutes);
        }
        $hours = intdiv($minutes, 60);

        return $minutes % 60 === 0 ? trans_choice('{1} 1 hora|[2,*] :count horas', $hours) : __(':h h :m min', ['h' => $hours, 'm' => $minutes % 60]);
    }
}
