<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\StageBatch;
use App\Domain\Services\Leads\Close\StageFill;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadFacts;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Csv;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Acciones con varios leads (0.78.0, modulos.md M18): exportar a CSV lo que se ve con los filtros de la lista y cambiar de
 * dueño o de etapa los elegidos (`ids`) o todos los que cumplen los filtros (`all`), con las mismas reglas de uno solo.
 */
final class LeadBulkController
{
    /** Leads por cambio: cada uno avisa a las automatizaciones y a los anuncios, igual que si se moviera a mano. */
    public const MAX = 500;

    public function __construct(private readonly CurrentWorkspace $current, private readonly LeadController $leads) {}

    /** GET leads/export?{filtros} — CSV con BOM; auditoría `leads.exported`. */
    public function export(Request $request, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.useLeads');
        Gate::authorize('ws.exportContacts');
        $workspace = $this->current->get();
        $pipeline = $this->leads->pipeline($request);
        $query = $this->leads->filtered($request, $pipeline);
        $audit->handle('leads.exported', null, ['count' => (clone $query)->count()], $workspace->id);
        // Se lee aquí: mientras se escribe el archivo ya no hay un espacio de trabajo activo.
        $stages = array_column($pipeline->stages, 'label', 'key');
        $team = $workspace->users()->pluck('users.name', 'users.id')->all();
        $tz = (string) $workspace->timezone;
        $workspaceId = $workspace->id;
        $currency = (string) $workspace->currency;
        $name = $pipeline->name;
        $reasons = LostReasons::for($workspaceId);

        return response()->streamDownload(function () use ($query, $stages, $team, $tz, $workspaceId, $currency, $name, $reasons): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['id', 'nombre', 'apellido', 'correo', 'telefono', 'ciudad', 'embudo', 'etapa', 'estado', 'servicio', 'valor', 'moneda', 'vendedor', 'temperatura', 'puntaje', 'origen', 'canal', 'campana',
                'proximo_paso', 'fecha_proximo_paso', 'creado', 'ultima_actividad', 'ganado', 'perdido', 'motivo', 'detalle_motivo'], ',', '"', '');
            $query->reorder()->chunkById(500, function ($leads) use ($out, $stages, $team, $tz, $workspaceId, $currency, $name, $reasons): void {
                $people = Contact::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('id', $leads->pluck('contact_id')->unique()->values()->all())->get()->keyBy('id');
                $at = fn ($date): string => $date !== null ? $date->copy()->setTimezone($tz)->format('Y-m-d H:i') : '';
                foreach ($leads as $l) {
                    /** @var Lead $l */
                    $c = $people->get($l->contact_id);
                    $source = (array) ($l->source ?? []);
                    $channel = is_string($source['channel'] ?? null) ? $source['channel'] : null;
                    fputcsv($out, Csv::row([
                        $l->publicId(), $c->first_name ?? '', $c->last_name ?? '', $c->email ?? '', $c->phone ?? '', (string) ($c?->getAttribute('city') ?? ''),
                        $name, (string) ($stages[$l->stage] ?? $l->stage), (string) ($l->won_at !== null ? __('Ganado') : ($l->lost_at !== null ? __('Perdido') : __('Abierto'))),
                        $l->service ?? '', $l->value_ws ?? '', $currency, (string) ($team[$l->owner_id ?? ''] ?? ''), (string) __('imagina_base.temperature.'.$l->temperature), (int) $l->score,
                        (string) __('imagina_base.origin.'.$l->origin), LeadFacts::channelLabel($channel) ?? '', is_string($source['utm_campaign'] ?? null) ? $source['utm_campaign'] : '',
                        $l->next_step ?? '', $at($l->next_step_at), $at($l->created_at), $at($l->last_activity_at), $at($l->won_at), $at($l->lost_at),
                        // Sin un motivo de la lista, lo que se escribió es el motivo, como antes de la 0.92.0.
                        $reasons->label($l->lost_reason_key) ?? $l->lost_reason ?? '', $l->lost_reason_key !== null ? ($l->lost_reason ?? '') : '',
                    ]), ',', '"', '');
                }
            });
            fclose($out);
        }, 'leads-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * POST leads/bulk {ids[] | all + filtros, owner_id? | to_stage?, lost_reason_key?, lost_reason?} — `owner_id` null deja sin dueño. Los
     * ganados no se mueven de etapa (borraría la venta) y «Ganado» se marca uno por uno, porque pide el valor.
     *
     * Si a la etapa le falta un dato obligatorio (0.92.0), pasan los completos y la respuesta dice cuáles quedaron y qué les falta (`left`, los
     * primeros `StageBatch::SHOWN`, y `left_count`); `anyway` los mueve sin eso.
     */
    public function update(Request $request, ChangeLeadStage $change, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'all' => ['nullable', 'boolean'],
            'ids' => ['nullable', 'required_without:all', 'array', 'max:'.self::MAX],
            'ids.*' => ['string', 'max:40'],
            'owner_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            // `to_stage`: `stage` es el filtro de la lista.
            'to_stage' => ['sometimes', 'string', 'max:32'],
            'lost_reason' => ['nullable', 'string', 'max:120'],
            'lost_reason_key' => ['nullable', 'string', 'max:40'],
            'anyway' => ['nullable', 'boolean'],
        ]);
        $changesOwner = array_key_exists('owner_id', $data);
        if (! $changesOwner && ! isset($data['to_stage'])) {
            throw ValidationException::withMessages(['to_stage' => __('Elige qué cambiar.')]);
        }
        if ($changesOwner && ! Gate::allows('ws.viewAllContacts')) {
            abort(403, __('Solo un dueño, administrador o mercadeo puede reasignar leads.'));
        }
        $owner = isset($data['owner_id']) ? $this->leads->member($data['owner_id']) : null;
        $pipeline = $this->leads->pipeline($request);
        $to = isset($data['to_stage']) ? $pipeline->stage($data['to_stage']) : null;
        if (isset($data['to_stage']) && ($to === null || $to['kind'] === 'won')) {
            throw ValidationException::withMessages(['to_stage' => $to === null ? __('Esa etapa no existe en el pipeline.') : __('Marca los ganados uno por uno: cada venta pide su valor.')]);
        }
        $query = $this->leads->filtered($request, $pipeline);
        if (! (bool) ($data['all'] ?? false)) {
            $query->whereIn('id', array_values(array_filter(array_map(fn ($id) => PrefixedId::decode(Lead::ID_PREFIX, (string) $id), $data['ids'] ?? []))));
        }
        $leads = $query->orderBy('id')->limit(self::MAX + 1)->get();
        if ($leads->isEmpty() || $leads->count() > self::MAX) {
            throw ValidationException::withMessages(['ids' => $leads->isEmpty() ? __('Elige al menos un lead.')
                : __('Son más de :max leads: usa un filtro y hazlo por partes.', ['max' => self::MAX])]);
        }
        $actor = (string) $request->user()?->getAuthIdentifier();
        $workspace = $this->current->get();
        $changed = 0;
        $won = 0;
        $batch = $to !== null ? StageBatch::check($workspace, $leads, $pipeline, $to) : null;
        $anyway = (bool) ($data['anyway'] ?? false);
        $lostKey = LostReasons::for($workspace->id)->picked($data['lost_reason_key'] ?? null);
        $left = 0;
        foreach ($leads as $lead) {
            $done = false;
            if ($changesOwner && $owner?->id !== $lead->owner_id) {
                LeadActivity::log($lead, 'owner', $actor, ['from' => $lead->owner_id !== null ? 'usr_'.$lead->owner_id : null, 'to' => $owner?->publicId(), 'to_name' => $owner?->name]);
                $lead->forceFill(['owner_id' => $owner?->id])->save();
                $done = true;
            }
            if ($to !== null && $lead->won_at !== null) {
                $won++;
            } elseif ($to !== null && ! $anyway && $batch?->missing($lead) !== []) {
                $left++;
            } elseif ($to !== null && $lead->stage !== $to['key']) {
                $fill = new StageFill(anyway: $anyway, without: $batch?->missing($lead));
                DB::transaction(fn () => $change->handle($workspace, $lead, (string) $to['key'], 'user', $actor, null, $data['lost_reason'] ?? null, fill: $fill, lostKey: $lostKey));
                $done = true;
            }
            $changed += $done ? 1 : 0;
        }
        if ($changed > 0) {
            $audit->handle('leads.bulk_updated', null, array_filter(['count' => $changed, 'stage' => $to['label'] ?? null, 'owner' => $changesOwner ? ($owner->name ?? (string) __('Sin asignar')) : null], fn ($v) => $v !== null), $workspace->id);
        }

        return response()->json(['changed' => $changed, 'selected' => $leads->count(), 'won' => $won, 'left' => $anyway ? [] : ($batch?->left() ?? []), 'left_count' => $left]);
    }
}
