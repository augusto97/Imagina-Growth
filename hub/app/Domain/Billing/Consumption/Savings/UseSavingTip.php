<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

use App\Domain\Billing\Consumption\Savings\Tips\OpenChatSteps;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use Illuminate\Support\Facades\DB;

/**
 * Los botones de «Cómo pagar menos» (0.94.0). Cada uno mira otra vez cómo están las cosas: lo que decía la pantalla pudo cambiar.
 */
final class UseSavingTip
{
    public function __construct(
        private readonly SaveFlow $save,
        private readonly PublishFlow $publish,
        private readonly SavingGroups $groups,
        private readonly SavingsReport $report,
        private readonly TriggerIndex $index,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Prende «Con el chat abierto, como mensaje del chat» en esas automatizaciones y las publica. Quien va por la mitad termina con lo que tenía.
     * La que tiene cambios sin publicar no se toca: se publicarían con esto.
     *
     * @param  list<string>  $ids  las automatizaciones que la persona vio
     * @return array{changed: list<array{id: string, name: string}>, skipped: list<array{id: string, name: string, reason: string}>}
     */
    public function openChat(Workspace $workspace, array $ids, User $user): array
    {
        $changed = $skipped = [];
        foreach (OpenChatSteps::off($workspace) as ['flow' => $flow, 'nodes' => $nodes]) {
            if (! in_array($flow->publicId(), $ids, true)) {
                continue;
            }
            $row = ['id' => $flow->publicId(), 'name' => $flow->name];
            $problem = $this->turnOn($flow, $nodes, $user);
            if ($problem === null) {
                $changed[] = $row;
                $this->audit->handle('flow.open_chat_on', $flow, ['name' => $flow->name], $workspace->id, null, $user->id);
            } else {
                $skipped[] = $row + ['reason' => $problem];
            }
        }
        if ($changed !== []) {
            $this->index->forget($workspace->id);
        }
        SavingsReport::forget($workspace); // también si ya estaba prendido: la lista era de antes

        return ['changed' => $changed, 'skipped' => $skipped];
    }

    /** Guarda el grupo de personas que se deja por fuera, o devuelve el que ya estaba. */
    public function group(Workspace $workspace, string $tip, User $user): Segment
    {
        return $this->groups->ensure($tip, $workspace, $user);
    }

    /** Le cuenta al equipo que un mensaje rinde más que tres. @return int a cuántas personas; 0 si ya se les contó o ya no aplica */
    public function tellTeam(Workspace $workspace, User $user): int
    {
        $tip = collect($this->report->handle($workspace)['tips'])->firstWhere('key', 'split_replies');
        $people = array_values(array_map('strval', (array) ($tip['people'] ?? [])));
        if ($tip === null || $people === [] || $tip['told_at'] !== null) {
            return 0;
        }
        $n = max(1, (int) $tip['messages'] - (int) $tip['agent']); // sin los del agente con IA
        SavingsReport::told($workspace);
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.fewer_messages', group: 'connections', title: __('Si cabe en un mensaje, mándalo en uno'),
            body: trans_choice('{1} Meta cobra cada mensaje de WhatsApp. En los últimos 30 días salió :n de más, por contestar en varios seguidos lo que cabía en uno. En el computador, con Shift+Enter bajas de línea sin enviar.|[2,*] Meta cobra cada mensaje de WhatsApp. En los últimos 30 días salieron :n de más, por contestar en varios seguidos lo que cabía en uno. En el computador, con Shift+Enter bajas de línea sin enviar.',
                $n, ['n' => NumberStyle::format($n)]),
            path: 'bandeja', dedupe: 'savings:split:'.now()->format('Y-m-d'), userIds: $people, always: true,
        ));
        $this->audit->handle('inbox.fewer_messages_told', null, ['people' => count($people)], $workspace->id, null, $user->id);

        return count($people);
    }

    /** @param  list<string>  $nodes */
    private function turnOn(Flow $flow, array $nodes, User $user): ?string
    {
        $version = $flow->currentVersion();
        if ($version === null || $flow->draftVersion() !== null) {
            return __('Tiene cambios sin publicar. Préndelo en su paso de WhatsApp y publica todo junto.');
        }
        $edit = new GraphEdit($version->parsed());
        foreach ($nodes as $node) {
            $edit->configure($node, [OpenChatSteps::OPTION => true]);
        }
        try {
            DB::transaction(function () use ($flow, $edit, $user): void {
                $this->save->saveDraft($flow, $edit->graph()->toArray());
                $this->publish->handle($flow->refresh(), $user->id);
            });
        } catch (InvalidFlow $e) {
            return $e->getMessage();
        }

        return null;
    }
}
