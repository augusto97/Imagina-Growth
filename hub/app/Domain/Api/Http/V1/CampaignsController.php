<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Support\ApiContext;
use App\Domain\Api\Support\ApiError;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Campañas (M10): la API solo crea borradores. Enviar o programar se aprueba en el panel,
 * donde pasan el chequeo de cumplimiento (consentimiento, horario legal y frecuencia).
 */
#[Group('Campañas', weight: 5)]
final class CampaignsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * Crear un borrador de campaña
     *
     * `name`, `channel` (email, whatsapp o sms) y, si quieres, `segment_ids` para la audiencia.
     * Queda en borrador: alguien del equipo la revisa y la envía desde el panel (`panel_url`). Con `needs_approval` en `true`, en ese negocio
     * toda campaña necesita aprobación: se le pide a quien aprueba desde su revisión y no sale antes.
     * Requiere `campaigns:write`. Acepta `Idempotency-Key`.
     */
    public function store(Request $request, RecordAuditLog $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'channel' => ['required', Rule::in(Campaign::CHANNELS)],
            'segment_ids' => ['sometimes', 'array', 'max:10'],
            'segment_ids.*' => ['string', 'max:40'],
        ]);
        $campaign = self::createDraft($this->current->id(), (string) $data['name'], (string) $data['channel'], (array) ($data['segment_ids'] ?? []), 'api:'.ApiContext::client($request)->publicId(), $audit);
        if (is_string($campaign)) {
            return ApiError::make(422, 'validation_failed', ApiError::defaultMessage(422), ['segment_ids' => [$campaign]]);
        }

        $workspace = Workspace::query()->findOrFail($campaign->workspace_id);

        return new JsonResponse(['data' => Presenters::campaign($campaign, ApprovalRule::required($workspace)) + ['panel_url' => self::panelUrl($campaign)]], 201);
    }

    /**
     * Borrador compartido por la API y el servidor MCP. Devuelve el mensaje de error si un
     * segmento no existe. Con `$message` (0.81.0, MCP) la campaña nace con su mensaje escrito para revisarlo.
     *
     * @param  array<mixed>  $segmentIds
     * @param  array{text: string, subject?: string|null}|null  $message
     */
    public static function createDraft(string $workspaceId, string $name, string $channel, array $segmentIds, string $source, RecordAuditLog $audit, ?array $message = null): Campaign|string
    {
        $include = [];
        foreach ($segmentIds as $publicId) {
            $segment = Segment::findByPublicId((string) $publicId);
            if ($segment === null) {
                return __('No existe el segmento :id.', ['id' => (string) $publicId]);
            }
            $include[] = $segment->id;
        }
        $campaign = Campaign::query()->create([
            'workspace_id' => $workspaceId,
            'name' => mb_substr($name, 0, 160),
            'channel' => $channel,
            'audience' => ['segments_include' => $include, 'segments_exclude' => [], 'all_contacts' => false, 'rules_include' => [], 'rules_exclude' => []],
            'created_by' => null,
        ]);
        if ($message !== null) {
            $written = CampaignMessages::written(Workspace::query()->findOrFail($workspaceId), $campaign, $message['text'], $message['subject'] ?? null);
            $campaign->forceFill(['template_id' => $written->id])->save();
        }
        $audit->handle('campaign.created', $campaign, ['name' => $campaign->name, 'channel' => $campaign->channel, 'source' => $source], $workspaceId);

        return $campaign->refresh();
    }

    public static function panelUrl(Campaign $campaign): string
    {
        return rtrim((string) config('app.url'), '/').'/w/'.PrefixedId::encode('ws', $campaign->workspace_id).'/campanas/'.$campaign->publicId();
    }
}
