<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Crm\CrmSync;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Sites\Models\Site;
use App\Domain\Webhooks\Actions\PublishWebhookEvent;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Eventos del hub de leads (eventos.md §4.6, esquema v5): `lead.created`,
 * `lead.stage_changed`, `lead.won` y `lead.lost`, con el mismo ID de evento si
 * se repiten (idempotentes). Alimentan flujos (18), segmentos, webhooks (M19) y
 * el envío al CRM externo.
 */
final class LeadEvents
{
    public function __construct(private readonly HubEvents $hubEvents, private readonly CrmSync $crm) {}

    /**
     * `$recoveredAt` (0.80.0): el evento queda con su fecha real para los reportes y no dispara nada. Uno que nace de un WhatsApp que
     * atiende otro asistente (0.87.0) entra igual, pero no empieza una automatización que le escriba encima.
     */
    public function created(Workspace $workspace, Lead $lead, ?CarbonImmutable $recoveredAt = null): void
    {
        $this->emit($workspace, $lead, 'lead.created', self::props($workspace, $lead), 'created:'.$lead->id, $recoveredAt,
            startsFlows: $lead->origin !== 'whatsapp' || ! OtherAssistant::attends($lead->contact_id));
        $this->crm($lead, 'created');
    }

    /**
     * Lo que se dice de un lead, sin datos de la persona. También lo lleva una automatización «Cuando algo no pasa» (0.93.0).
     *
     * @return array<string, mixed>
     */
    public static function props(Workspace $workspace, Lead $lead): array
    {
        return [
            'lead_id' => $lead->publicId(),
            'origin' => $lead->origin,
            'service' => $lead->service,
            'score' => $lead->score,
            'temperature' => $lead->temperature,
            'channel' => is_string($lead->source['channel'] ?? null) ? mb_substr($lead->source['channel'], 0, 32) : null,
            'form_id' => is_string($lead->source['form_id'] ?? null) ? $lead->source['form_id'] : null,
            'value' => $lead->value_ws,
            'currency' => $lead->value_ws !== null ? $workspace->currency : null,
        ];
    }

    public function stageChanged(Workspace $workspace, Lead $lead, string $from, string $to, string $by, int $seq): void
    {
        // `pipeline_id` (v11, 0.46.0): una automatización «al entrar a la etapa» filtra por el embudo, porque dos embudos
        // pueden tener una etapa con la misma clave.
        $this->emit($workspace, $lead, 'lead.stage_changed', ['lead_id' => $lead->publicId(), 'from' => $from, 'to' => $to, 'by' => $by, 'pipeline_id' => Pipelines::for($lead)->publicId()], "stage:{$lead->id}:{$seq}");
        $this->crm($lead, 'stage_changed');
    }

    /**
     * Deshicieron un cambio de etapa (0.84.0, `UndoLeadMove`): solo se enteran los webhooks y el CRM, para que no se queden con la
     * etapa equivocada. No dispara automatizaciones ni queda en los reportes.
     */
    public function stageRestored(Workspace $workspace, Lead $lead, string $from, string $undone): void
    {
        $properties = ['lead_id' => $lead->publicId(), 'from' => $from, 'to' => $lead->stage, 'by' => 'user', 'pipeline_id' => Pipelines::for($lead)->publicId()];
        $id = self::eventId($workspace->id, "undone:{$lead->id}:{$undone}");
        DB::afterCommit(fn () => rescue(fn () => app(PublishWebhookEvent::class)->handle($workspace->id, 'lead.stage_changed', $id, now()->toIso8601String(), $lead->site_id, $lead->contact_id, $properties)));
        $this->crm($lead, 'stage_changed');
    }

    public function won(Workspace $workspace, Lead $lead): void
    {
        $days = $lead->won_at !== null && $lead->created_at !== null ? (int) max(0, floor($lead->created_at->diffInDays($lead->won_at))) : null;
        $this->emit($workspace, $lead, 'lead.won', [
            'lead_id' => $lead->publicId(),
            'value' => $lead->value_ws,
            'currency' => $lead->value_ws !== null ? $workspace->currency : null,
            'days_to_win' => $days,
            'service' => $lead->service,
        ], 'won:'.$lead->id.':'.$lead->won_at?->getTimestamp());
        $this->crm($lead, 'won');
    }

    /**
     * v8: el lead entró a una etapa de cotización (LeadDefaults::QUOTE_STAGES: propuesta, cotizado u oferta).
     * Dispara el flujo 22 «Cotización sin respuesta». Una vez por cada entrada a la etapa. No sale si ese lead ya tiene una cotización
     * mandada desde la app (0.92.0): esa ya lo dijo, con su total.
     */
    public function quoteSent(Workspace $workspace, Lead $lead, string $stage, int $seq): void
    {
        if (SalesQuote::query()->where('lead_id', $lead->id)->whereNotNull('sent_at')->where('status', '!=', 'cancelled')->exists()) {
            return;
        }
        $this->emit($workspace, $lead, 'quote.sent', [
            'source' => 'stage',
            'lead_id' => $lead->publicId(),
            'stage' => $stage,
            'service' => $lead->service !== null ? mb_substr($lead->service, 0, 160) : null,
            'value' => $lead->value_ws,
            'currency' => $lead->value_ws !== null ? $workspace->currency : null,
        ], "quote:{$lead->id}:{$seq}");
    }

    /** `reason` es el motivo en una línea, como se lee; `reason_key` (0.92.0), su clave en la lista del negocio, que no cambia si le cambian el nombre. */
    public function lost(Workspace $workspace, Lead $lead): void
    {
        $reason = LostReasons::for($workspace->id)->text($lead->lost_reason_key, $lead->lost_reason);
        $this->emit($workspace, $lead, 'lead.lost', ['lead_id' => $lead->publicId(), 'reason' => $reason !== null ? mb_substr($reason, 0, 120) : null, 'reason_key' => $lead->lost_reason_key], 'lost:'.$lead->id.':'.$lead->lost_at?->getTimestamp());
        $this->crm($lead, 'lost');
    }

    /** @param array<string, mixed> $properties */
    private function emit(Workspace $workspace, Lead $lead, string $event, array $properties, string $key, ?CarbonImmutable $recoveredAt = null, bool $startsFlows = true): void
    {
        $site = $lead->site_id !== null ? Site::query()->find($lead->site_id) : null;
        try {
            $this->hubEvents->emitMany($workspace, [['event' => $event, 'properties' => $properties, 'contact_id' => $lead->contact_id, 'site' => $site,
                'at' => $recoveredAt ?? now()->toImmutable(), 'event_id' => self::eventId($workspace->id, $key)]], publish: $recoveredAt === null, startsFlows: $startsFlows);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param 'created'|'stage_changed'|'won'|'lost' $event */
    private function crm(Lead $lead, string $event): void
    {
        try {
            $external = $this->crm->push($lead, $event);
        } catch (Throwable $e) {
            report($e);

            return;
        }
        if ($external !== null && $lead->external_crm_id === null) {
            $lead->forceFill(['external_crm_id' => mb_substr($external, 0, 64)])->saveQuietly();
        }
    }

    /** UUID determinista: el mismo cambio no se duplica si se reintenta. */
    public static function eventId(string $workspaceId, string $key): string
    {
        return Uuid::uuid5('6f1c2a90-7d4e-5b3a-9c1e-1a2b3c4d5e6f', $workspaceId.':lead:'.$key)->toString();
    }
}
