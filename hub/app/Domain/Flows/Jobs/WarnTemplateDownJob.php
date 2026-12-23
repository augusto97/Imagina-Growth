<?php

declare(strict_types=1);

namespace App\Domain\Flows\Jobs;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\FlowAttention;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Actions\NotifyTeam;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Meta pausó, rechazó o desactivó una plantilla de WhatsApp que usa una automatización activa (0.84.0, modulos.md M09): un aviso
 * a dueños y administradores con lo que pasó y la automatización. Una vez por plantilla y estado al día. Se encola cuando cambia
 * el estado (aviso de Meta o sincronización). Una revisión de minutos no avisa.
 */
final class WarnTemplateDownJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Estados en los que Meta todavía puede aprobarla sola en minutos, o ya se puede enviar. */
    private const FINE = ['APPROVED', 'PENDING', 'IN_APPEAL'];

    public int $tries = 3;

    public function __construct(public string $workspaceIdValue, public string $waTemplateId)
    {
        $this->onQueue('flows');
    }

    /** Solo si ya no se puede enviar y el negocio tiene automatizaciones activas. */
    public static function dispatchIfDown(WaTemplate $template): void
    {
        if (! in_array(strtoupper($template->status), self::FINE, true)
            && DB::table('flows')->where('workspace_id', $template->workspace_id)->where('status', Flow::ACTIVE)->exists()) {
            self::dispatch($template->workspace_id, $template->id)->afterCommit();
        }
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(NotifyTeam $notify): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $template = WaTemplate::query()->find($this->waTemplateId);
        if ($workspace === null || $template === null || in_array(strtoupper($template->status), self::FINE, true)) {
            return; // ya volvió
        }
        $flows = Flow::query()->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->orderBy('name')->get(['id', 'workspace_id', 'name', 'current_version_id'])->keyBy('id');
        $graphs = FlowVersion::query()->whereIn('id', $flows->pluck('current_version_id'))->get(['id', 'flow_id', 'graph'])
            ->mapWithKeys(fn (FlowVersion $v): array => [$v->flow_id => is_array($v->graph) ? $v->graph : null])->all();
        $message = null;
        $affected = [];
        foreach (FlowAttention::templates($workspace->id, $graphs) as $flowId => $problems) {
            foreach ($problems as $problem) {
                if ($problem['wa_template_id'] === $template->id) {
                    $affected[$flowId] = $flows->get($flowId);
                    $message ??= $problem['message'];
                }
            }
        }
        $affected = array_values(array_filter($affected));
        if ($affected === [] || $message === null) {
            return;
        }
        $first = $affected[0];
        $others = count($affected) - 1;
        $what = $others === 0 ? __('«:name»', ['name' => $first->name]) : trans_choice('«:name» y otra automatización|«:name» y otras :count automatizaciones', $others, ['name' => $first->name]);
        $notify->handle($workspace, new TeamNotice(
            kind: 'flow.template_down', group: 'connections',
            title: match (strtoupper($template->status)) {
                'PAUSED' => __('Meta pausó un mensaje de :flows', ['flows' => $what]),
                'REJECTED' => __('Meta rechazó un mensaje de :flows', ['flows' => $what]),
                default => __('Meta desactivó un mensaje de :flows', ['flows' => $what]),
            },
            body: $message.' '.__('Los mensajes que no tengan otro camino esperan hasta un día: si se arregla antes, salen solos.'),
            path: $others === 0 ? 'flujos/'.$first->publicId() : 'flujos',
            dedupe: 'flow.template_down:'.$template->id.':'.strtoupper($template->status),
            subjectType: 'flow', subjectId: $first->id,
        ));
    }
}
