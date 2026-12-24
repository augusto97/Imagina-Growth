<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes\Campaign;

use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * La campaña que propone un punto (0.89.0): `run` la arma, la pasa por la revisión de siempre (`ReviewCampaign`: consentimiento, horario
 * legal, límite de mensajes, costo) y la ve como la verá el cliente, dentro de una transacción que se deshace: abrir la hoja no crea nada.
 * `create` la deja de verdad, igual a la que se vio.
 */
final class CampaignTrial
{
    public function __construct(private readonly ReviewCampaign $review, private readonly LiquidTemplateRenderer $renderer) {}

    /**
     * @param  array<string, string>  $copy
     * @return array{cost: array<string, mixed>, compliance: array<string, mixed>, preview: array<string, mixed>|null}
     */
    public function run(Workspace $workspace, CampaignProposal $proposal, CampaignWay $way, array $copy, CarbonImmutable $at): array
    {
        DB::beginTransaction();
        try {
            $campaign = self::create($workspace, $proposal, $way, $copy, $at, null);
            $message = Template::query()->findOrFail((string) $campaign->template_id);

            return $this->review->handle($workspace, $campaign) + ['preview' => $this->preview($workspace, $message)];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  array<string, string>  $copy
     * @param  CarbonImmutable|null  $at  null: apenas se apruebe (la que se va a cambiar en el editor)
     * @param  int|null  $dailyCap  a cuántas personas al día, si Meta no deja escribirles a todas de una vez
     */
    public static function create(Workspace $workspace, CampaignProposal $proposal, CampaignWay $way, array $copy, ?CarbonImmutable $at, ?string $userId, ?int $dailyCap = null): Campaign
    {
        $campaign = Campaign::query()->create([
            'workspace_id' => $workspace->id, 'name' => mb_substr($proposal->name, 0, 160), 'channel' => $way->channel, 'audience' => $proposal->audience,
            'send_mode' => $at === null ? 'now' : 'scheduled', 'send_at' => $at?->utc(), 'daily_cap' => $dailyCap, 'created_by' => $userId,
        ]);
        $message = $way->template !== null
            ? CampaignMessages::copy($campaign, $way->template, 'A', $userId)
            : CampaignMessages::create($campaign, 'A', CampaignMessages::designAttributes($workspace, $way->key, $copy), $userId);
        $campaign->forceFill(['template_id' => $message->id])->save();

        return $campaign;
    }

    /** @return array<string, mixed>|null con el nombre de una persona de ejemplo y lo demás de este negocio; null si no se puede ver */
    private function preview(Workspace $workspace, Template $message): ?array
    {
        $whatsapp = $message->channel === 'whatsapp';
        // Un WhatsApp se ve con su texto, aunque Meta todavía no lo apruebe (como en el editor).
        $source = $whatsapp ? $message->replicate()->fill(['channel' => 'sms']) : $message;
        try {
            $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
            $seen = $this->renderer->renderTemplate($source, new RenderContext($workspace, null, $sample));
        } catch (TemplateRenderException $e) {
            report($e);

            return null;
        }

        return $whatsapp
            ? ['kind' => 'whatsapp', 'text' => $seen->text] + Arr::only(SubmitWhatsAppTemplate::compose($message), ['footer', 'buttons'])
            : ['kind' => 'email', 'subject' => $seen->subject, 'preheader' => $seen->preheader, 'html' => $seen->html];
    }
}
