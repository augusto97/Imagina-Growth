<?php

declare(strict_types=1);

namespace App\Domain\Cases\Console;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\CaseMessenger;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * El reloj de los casos, cada 15 minutos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.2): avisa los que se vencen, vuelve a poner en revisión los
 * que esperaban hasta hoy y manda lo que se quedó sin salir. Una falla con uno no detiene los demás.
 */
final class CasesCommand extends Command
{
    /** Tres días hábiles antes son, con un fin de semana largo, muchos menos que estos. */
    private const SOON_DAYS = 12;

    /** Un paso guardado hace más de esto y que sigue sin salir se quedó a medias. */
    private const STUCK_MINUTES = 3;

    /** Pasado un día ya no se manda: queda en la página del caso. */
    private const GIVE_UP_HOURS = 24;

    protected $signature = 'igr:cases:tick {--limit=2000 : Cuántos revisa por vuelta}';

    protected $description = 'Avisa los casos que se vencen y retoma los que esperaban';

    public function handle(CurrentWorkspace $current, CaseDesk $desk, CaseMessenger $messenger): int
    {
        $limit = max(1, (int) $this->option('limit'));
        // Los que ya avisaron que se vencieron no tienen más avisos: quedan por fuera, o llenarían cada vuelta.
        $due = SupportCase::withoutWorkspaceScope()->whereIn('status', SupportCase::OPEN)->whereNotNull('contact_id')->where('due_at', '<', now()->addDays(self::SOON_DAYS))
            ->where(fn ($q) => $q->whereNull('warned')->orWhere('warned', '!=', 'late'))->orderBy('due_at')->limit($limit)->get();
        $check = SupportCase::withoutWorkspaceScope()->where('status', 'waiting')->whereNotNull('contact_id')->where('check_on', '<=', now()->addDay()->toDateString())->orderBy('check_on')->limit($limit)->get();
        $told = $this->each($current, 'tick', $due->concat($check)->unique('id')->all(), fn (SupportCase $c): bool => $desk->tick($c) !== []);

        $stuck = SupportCaseEvent::withoutWorkspaceScope()->where('sent_by', SupportCaseEvent::PENDING)->where('created_at', '<', now()->subMinutes(self::STUCK_MINUTES))->orderBy('created_at')->limit($limit)->get();
        $sent = $this->each($current, 'send', $stuck->all(), function (SupportCaseEvent $event, Workspace $ws) use ($messenger): bool {
            $case = $event->created_at?->gt(now()->subHours(self::GIVE_UP_HOURS)) === true ? SupportCase::query()->find($event->case_id) : null;
            if ($case === null) {
                $event->sentVia('page', null);

                return false;
            }

            return $messenger->send($ws, $case, $event, $event->actor === 'team' ? $event->user_id : null)->via !== 'page';
        });
        $this->line(sprintf('%d avisos, %d mensajes retomados.', $told, $sent));

        return self::SUCCESS;
    }

    /**
     * @template T of SupportCase|SupportCaseEvent
     *
     * @param  array<array-key, T>  $rows
     * @param  callable(T, Workspace): bool  $work
     */
    private function each(CurrentWorkspace $current, string $what, array $rows, callable $work): int
    {
        $done = 0;
        foreach (collect($rows)->groupBy('workspace_id') as $workspaceId => $of) {
            $workspace = Workspace::query()->find((string) $workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($workspace, $of, $what, $work, &$done): void {
                foreach ($of as $row) {
                    KeepGoing::run('cases.'.$what, function () use ($workspace, $row, $work, &$done): void {
                        $done += $work($row, $workspace) ? 1 : 0;
                    }, ['workspace' => $workspace->id, 'row' => $row->id]);
                }
            });
        }

        return $done;
    }
}
