<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Api\Http\V1\CampaignsController;
use App\Domain\Api\Http\V1\Presenters;
use App\Domain\Approvals\ApprovalGate;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Preparar una campaña')]
#[Description('Crea un BORRADOR de campaña (correo, WhatsApp o SMS) para uno o más segmentos. Con `text` (y `subject` en un correo) deja también el mensaje escrito. No envía nada: alguien del equipo revisa el contenido, el cumplimiento y el horario, y la envía desde el panel en el enlace que devuelve.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
final class DraftCampaignTool extends Tool
{
    protected string $name = 'draft_campaign';

    /** Lo más largo que acepta cada canal (un WhatsApp, el tope de Meta; un SMS largo se avisa en `message_problems`). */
    private const TEXT_MAX = ['email' => 8000, 'whatsapp' => 1024, 'sms' => 480];

    public function handle(Request $request, RecordAuditLog $audit): Response
    {
        if (($denied = McpContext::deny('campaigns:write')) !== null) {
            return $denied;
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'channel' => ['required', 'in:'.implode(',', Campaign::CHANNELS)],
            'segment_ids' => ['nullable', 'array', 'max:10'],
            'segment_ids.*' => ['string', 'max:40'],
            'text' => ['nullable', 'string', 'max:'.(self::TEXT_MAX[(string) $request->string('channel')] ?? self::TEXT_MAX['email'])],
            'subject' => ['nullable', 'string', 'max:150'],
        ]);
        $text = trim((string) ($data['text'] ?? ''));
        $client = McpContext::client();
        $campaign = CampaignsController::createDraft(McpContext::workspace()->id, (string) $data['name'], (string) $data['channel'], (array) ($data['segment_ids'] ?? []), 'mcp:'.($client?->publicId() ?? '-'), $audit,
            $text !== '' ? ['text' => $text, 'subject' => $data['subject'] ?? null] : null);
        if (is_string($campaign)) {
            return Response::error($campaign);
        }

        $message = $text !== '' && $campaign->template_id !== null ? Template::query()->find($campaign->template_id) : null;
        $workspace = McpContext::workspace();
        $asks = ApprovalRule::required($workspace);

        return Response::json([
            'campaign' => Presenters::campaign($campaign, $asks),
            'message' => $message === null ? 'missing' : 'written',
            // Lo que hay que corregir antes de enviarla, en palabras (un SMS que no cabe, una variable que no existe…).
            'message_problems' => $message === null ? [] : array_column(TemplateChecks::blockers($message, $workspace), 'message'),
            'approval_url' => CampaignsController::panelUrl($campaign),
            'note' => match (true) {
                $message === null => __('Es un borrador sin mensaje: no se envió nada. Pide a la persona que escriba el mensaje, lo revise y lo envíe desde el panel.'),
                $campaign->channel === 'whatsapp' => __('Es un borrador: no se envió nada. Pide a la persona que lo revise en el panel; con WhatsApp oficial, desde ahí se manda a aprobar a Meta antes de enviarlo.'),
                default => __('Es un borrador: no se envió nada. Pide a la persona que lo revise y lo envíe desde el panel.'),
            }.($asks ? ' '.ApprovalGate::reason($workspace, null).' '.__('Se pide desde la revisión de la campaña, en el panel.') : ''),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(160)->description('Nombre interno de la campaña.')->required(),
            'channel' => $schema->string()->enum(Campaign::CHANNELS)->description('Canal.')->required(),
            'segment_ids' => $schema->array()->items($schema->string())->max(10)->description('Segmentos de la audiencia (sg_…), de list_segments.'),
            'text' => $schema->string()->description('El mensaje completo. Correo: texto sin HTML, con una línea en blanco entre párrafos. SMS: corto, que quepa en un mensaje. Se puede usar {{ contacto.nombre }}. Los precios, los cupones y las fechas son los que dio la persona.'),
            'subject' => $schema->string()->max(150)->description('Solo en un correo: el asunto. Sin él se usa el nombre de la campaña.'),
        ];
    }
}
