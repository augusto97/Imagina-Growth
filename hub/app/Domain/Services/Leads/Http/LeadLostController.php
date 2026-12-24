<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Services\Leads\Close\LostGroups;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\LostReport;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Por qué se pierden (0.92.0, docs/diseno/venta-en-el-chat.md §4): la lista de motivos, los textos viejos agrupados y el informe. La lista la ve quien usa
 * los leads y la cambia quien maneja el embudo; el informe de quien no ve todos los contactos es el de sus leads.
 */
final class LeadLostController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET leads/lost-reasons */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useLeads');

        return response()->json($this->list(LostReasons::for($this->current->id())));
    }

    /** PUT leads/lost-reasons {on, reasons?: [{key?, label}]} — con `reasons`, la lista queda como viene; el que falta deja de poderse elegir. */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate([
            'on' => ['required', 'boolean'],
            'reasons' => ['sometimes', 'array', 'max:'.LostReasons::MAX],
            'reasons.*.key' => ['nullable', 'string', 'max:40'],
            'reasons.*.label' => ['required', 'string', 'max:'.LostReasons::LABEL_MAX],
        ]);
        $id = $this->current->id();
        $list = DB::transaction(function () use ($data, $id): LostReasons {
            DB::table('lead_settings')->where('workspace_id', $id)->lockForUpdate()->first();
            $list = LostReasons::for($id)->switched((bool) $data['on']);
            if (isset($data['reasons'])) {
                ksort($data['reasons']); // lo validado llega primero con los que traen clave
                $list = $list->with(array_values(array_map(fn (array $r) => ['key' => $r['key'] ?? null, 'label' => (string) $r['label']], $data['reasons'])), LostReasons::used());
            }
            $list->save($id);

            return $list;
        });
        $this->audit->handle('lead.lost_reasons_saved', null, ['on' => $list->on, 'count' => count($list->live())], $id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->list($list));
    }

    /** GET leads/lost-reasons/groups — los textos escritos a mano y a qué motivo se parece cada uno. No cambia nada. */
    public function groups(): JsonResponse
    {
        Gate::authorize('ws.manageServices');

        return response()->json(LostGroups::propose(LostReasons::for($this->current->id())));
    }

    /** POST leads/lost-reasons/groups {groups: [{key, texts}]} — lo que la persona aceptó. */
    public function group(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $list = LostReasons::for($this->current->id());
        $data = $request->validate([
            'groups' => ['required', 'array', 'min:1', 'max:'.LostReasons::MAX],
            'groups.*.key' => ['required', 'string', Rule::in(array_keys($list->live()))],
            'groups.*.texts' => ['required', 'array', 'min:1', 'max:'.LostGroups::TEXTS],
            'groups.*.texts.*' => ['required', 'string', 'max:255'],
        ], ['groups.*.key.in' => __('Ese motivo ya no está en tu lista: elige otro.')]);
        $changed = LostGroups::apply(array_values(array_map(fn (array $g) => ['key' => (string) $g['key'], 'texts' => array_values(array_map('strval', $g['texts']))], $data['groups'])));
        if ($changed > 0) {
            $this->audit->handle('lead.lost_reasons_grouped', null, ['count' => $changed], $this->current->id(), null, (string) $request->user()?->getAuthIdentifier());
        }

        return response()->json(['changed' => $changed] + LostGroups::propose($list));
    }

    /** DELETE leads/lost-reasons/groups/{batch} — «Deshacer»: vuelven a quedar solo con lo que se escribió. */
    public function ungroup(Request $request, string $batch): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $changed = LostGroups::undo($batch);
        if ($changed > 0) {
            $this->audit->handle('lead.lost_reasons_ungrouped', null, ['count' => $changed], $this->current->id(), null, (string) $request->user()?->getAuthIdentifier());
        }

        return response()->json(['changed' => $changed] + LostGroups::propose(LostReasons::for($this->current->id())));
    }

    /** GET leads/lost?days=&pipeline= — con el periodo y el embudo de los indicadores. */
    public function report(Request $request, LostReport $report): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['days' => ['nullable', 'integer', 'in:7,30,90,365'], 'pipeline' => ['nullable', 'string', 'max:40']]);
        $ws = $this->current->get();
        $pipeline = isset($data['pipeline']) ? (LeadPipeline::findByPublicId($data['pipeline']) ?? abort(404)) : Pipelines::default($ws->id);
        $days = (int) ($data['days'] ?? 30);
        $to = CarbonImmutable::now((string) ($ws->timezone ?? 'America/Bogota'))->addDay()->startOfDay();
        $owner = Gate::allows('ws.viewAllContacts') ? null : (string) $request->user()?->getAuthIdentifier();

        return response()->json($report->handle($ws, $pipeline, $to->subDays($days), $to, $owner) + ['days' => $days, 'currency' => $ws->currency, 'can_manage' => Gate::allows('ws.manageServices')]);
    }

    /** PATCH leads/{lead}/lost-reason {lost_reason_key?, lost_reason?} — corregir por qué se perdió uno que ya está perdido. */
    public function change(Request $request, string $lead): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $l = Lead::findByPublicId($lead);
        $userId = (string) $request->user()?->getAuthIdentifier();
        if ($l === null || ! LeadController::canOpen($l, $userId)) {
            abort(404);
        }
        $data = $request->validate(['lost_reason_key' => ['nullable', 'string', 'max:40'], 'lost_reason' => ['nullable', 'string', 'max:120']]);
        if ($l->lost_at === null) {
            throw ValidationException::withMessages(['lost_reason_key' => __('Este lead ya no está perdido.')]);
        }
        $list = LostReasons::for($this->current->id());
        $picked = $data['lost_reason_key'] ?? null;
        [$key, $detail] = $list->read($picked === $l->lost_reason_key ? $picked : $list->picked($picked), $data['lost_reason'] ?? null);
        if ($key !== $l->lost_reason_key || $detail !== $l->lost_reason) {
            $l->forceFill(['lost_reason_key' => $key, 'lost_reason' => $detail, 'lost_reason_batch' => null])->save();
            LeadActivity::log($l, 'lost_reason', $userId, array_filter(['reason' => $detail, 'reason_key' => $key, 'reason_label' => $list->label($key)], fn ($v) => $v !== null));
        }

        return response()->json(LeadPresenter::detail($this->current->get(), $l));
    }

    /** @return array<string, mixed> */
    private function list(LostReasons $list): array
    {
        $used = LostReasons::used();

        return ['on' => $list->on, 'can_manage' => Gate::allows('ws.manageServices'), 'max' => LostReasons::MAX, 'to_group' => LostGroups::pending(),
            'reasons' => array_map(fn (array $r) => $r + ['used' => $used[$r['key']] ?? 0], $list->all())];
    }
}
