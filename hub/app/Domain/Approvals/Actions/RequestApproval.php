<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Actions;

use App\Domain\Approvals\Facts\CampaignFacts;
use App\Domain\Approvals\Facts\MessageFacts;
use App\Domain\Approvals\Facts\SeenCopy;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalBook;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\ApprovalNotices;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Approvals\Support\ApprovalTimes;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Campaigns\Actions\ApproveCampaign;
use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Pedir aprobación» (0.94.0): guarda la copia de lo que la persona va a ver de cada campaña y le manda un solo enlace. Pedirla otra vez, o a
 * otra persona, reemplaza la de antes.
 *
 * Lo que la frenaría al salir se mira aquí: a nadie se le pide que apruebe algo que no va a poder enviarse. Que Meta todavía no apruebe el
 * mensaje no la frena: las dos aprobaciones se pueden esperar a la vez.
 */
final class RequestApproval
{
    public const MAX = 20;

    /** Con menos tiempo que esto no alcanza ni a abrirla. */
    private const LEAST_MINUTES = 10;

    public function __construct(private readonly ReviewCampaign $review, private readonly SeenCopy $copy, private readonly RecordAuditLog $audit) {}

    /** @param list<Campaign> $campaigns */
    public function handle(Workspace $workspace, array $campaigns, Approver $to, string $onApprove, string $byUserId): ApprovalRequest
    {
        if ($campaigns === [] || count($campaigns) > self::MAX) {
            throw ValidationException::withMessages(['campaigns' => __('Elige entre una y :max campañas.', ['max' => self::MAX])]);
        }
        if ($to->userId === $byUserId) {
            throw ValidationException::withMessages(['to' => __('No te la puedes pedir a ti. Elige a otra persona o prográmala.')]);
        }
        if (! ApprovalRule::accepts($workspace, $to)) {
            throw ValidationException::withMessages(['to' => __('En este negocio aprueba :names. Pídesela a esa persona, o cambia quién aprueba en Privacidad y consentimiento → Reglas de envío.', ['names' => implode(' '.__('o').' ', array_slice(ApprovalRule::names($workspace), 0, 3))])]);
        }
        $this->askable($workspace, $campaigns);
        foreach ($campaigns as $campaign) {
            if ($campaign->compliance_check === null || ! ReviewCampaign::isRecent($campaign)) {
                $this->review->handle($workspace, $campaign);
            }
            if ($campaign->compliance_check === null) {
                throw ValidationException::withMessages(['campaigns' => $this->named($campaigns, $campaign, self::moved())]);
            }
            if ((int) ($campaign->compliance_check['will_receive'] ?? 0) < 1) {
                throw ValidationException::withMessages(['campaigns' => $this->named($campaigns, $campaign, __('Hoy no la recibiría nadie. Revisa a quién va.'))]);
            }
        }
        $request = DB::transaction(fn (): ApprovalRequest => $this->save($workspace, $campaigns, $to, $onApprove, $byUserId));
        foreach ($request->items as $item) {
            $this->audit->handle('campaign.approval_requested', $item->campaign, ['channel' => $to->channel, 'on_approve' => $onApprove], $workspace->id, userId: $byUserId);
        }
        if (ApprovalNotices::ask($workspace, $request)) {
            $request->forceFill(['sent_at' => now()])->save();
        }

        return $request;
    }

    /**
     * Lo que impide pedirla, en palabras; null si se puede.
     */
    public static function problem(Workspace $workspace, Campaign $campaign): ?string
    {
        try {
            self::assertAskable($workspace, $campaign);

            return null;
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        }
    }

    private static function assertAskable(Workspace $workspace, Campaign $campaign): void
    {
        if ($campaign->status !== Campaign::DRAFT) {
            throw ValidationException::withMessages(['status' => __('Ya está programada o en marcha: la aprobación se pide de una campaña en borrador.')]);
        }
        $current = CurrentApproval::of($campaign);
        if ($current !== null && $current->status === ApprovalItem::APPROVED && CampaignFacts::of($campaign)->changedFrom((array) $current->seen['parts']) === []) {
            throw ValidationException::withMessages(['status' => __(':name ya la aprobó. Prográmala.', ['name' => Approver::first($current->answered_name)])]);
        }
        ApproveCampaign::assertReady($campaign);
        if ($campaign->send_mode !== 'now' && $campaign->send_at !== null && $campaign->send_at->isBefore(now()->addMinutes(self::LEAST_MINUTES))) {
            throw ValidationException::withMessages(['send_at' => $campaign->send_at->isPast() ? __('Elige una fecha de envío en el futuro.') : __('Sale en menos de :minutes minutos. Elige una hora más tarde, para que la alcance a ver.', ['minutes' => self::LEAST_MINUTES])]);
        }
        ApproveCampaign::assertDeadline($campaign);
        ApproveCampaign::assertPace($workspace, $campaign);
        ApproveCampaign::assertChannel($campaign);
        ApproveCampaign::assertMessage($workspace, $campaign);
        ApproveCampaign::assertCoupon($campaign);
        foreach (ReviewCampaign::templateIssues($campaign) as $issue) {
            if (! in_array($issue['code'], [WhatsAppApproval::PENDING, WhatsAppApproval::NOT_LINKED], true)) {
                throw ValidationException::withMessages(['template_id' => $issue['message']]);
            }
        }
        foreach (Template::query()->whereIn('id', array_values(array_filter(array_column(CampaignFacts::versions($campaign), 'template_id'))))->get() as $template) {
            if (MessageFacts::unsent($campaign, $template)) {
                throw ValidationException::withMessages(['template_id' => $template->wa_next_template_id !== null
                    ? __('Meta todavía está revisando el cambio que le hiciste al mensaje, y mientras tanto saldría el de antes. Pídela cuando Meta responda.')
                    : __('Cambiaste el mensaje y todavía no lo mandas a Meta: saldría el de antes. Mándalo desde «Tu mensaje» y vuelve a pedirla.')]);
            }
        }
    }

    /** @param list<Campaign> $campaigns */
    private function askable(Workspace $workspace, array $campaigns): void
    {
        $problems = [];
        foreach ($campaigns as $campaign) {
            if (($problem = self::problem($workspace, $campaign)) !== null) {
                $problems[] = $this->named($campaigns, $campaign, $problem);
            }
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['campaigns' => $problems]);
        }
    }

    private static function moved(): string
    {
        return __('Alguien la cambió mientras la pedías. Ábrela otra vez y revísala.');
    }

    /**
     * Con varias, de cuál se habla.
     *
     * @param  list<Campaign>  $campaigns
     */
    private function named(array $campaigns, Campaign $campaign, string $text): string
    {
        return count($campaigns) === 1 ? $text : '«'.$campaign->name.'»: '.$text;
    }

    /** @param list<Campaign> $campaigns */
    private function save(Workspace $workspace, array $campaigns, Approver $to, string $onApprove, string $byUserId): ApprovalRequest
    {
        $now = CarbonImmutable::now();
        // Todas bloqueadas a la vez y en el mismo orden: nadie las cambia mientras se copia lo que se va a ver.
        $rows = Campaign::query()->whereIn('id', array_map(fn (Campaign $c): string => (string) $c->id, $campaigns))->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            if ($row->status !== Campaign::DRAFT || $row->compliance_check === null) {
                throw ValidationException::withMessages(['campaigns' => $this->named($campaigns, $row, self::moved())]);
            }
        }
        $request = ApprovalRequest::query()->create(['workspace_id' => $workspace->id, 'requested_by' => $byUserId, 'channel' => $to->channel, 'approver_id' => $to->userId,
            'approver_name' => $to->name, 'approver_contact' => $to->contact, 'on_approve' => $onApprove]);
        $due = $rows->mapWithKeys(fn (Campaign $c): array => [(string) $c->id => ApprovalTimes::due($c, $now)])->all();
        $request->forceFill(['link_hash' => ApprovalLink::hash(ApprovalLink::token((string) $workspace->id, (string) $request->id)), 'expires_at' => $due === [] ? null : max($due)])->save();
        foreach ($rows->sortBy(fn (Campaign $c): string => $due[(string) $c->id]->format('YmdHis').$c->name)->values() as $position => $campaign) {
            $facts = CampaignFacts::of($campaign);
            $previous = self::lastSeen($campaign, $to);
            ApprovalBook::add($request, $campaign, $facts, $this->copy->handle($workspace, $campaign, $facts, $now), [
                'position' => $position, 'due_at' => $due[(string) $campaign->id], 'remind_at' => ApprovalTimes::remind($workspace, $due[(string) $campaign->id], $now), 'previous_id' => $previous?->id,
            ]);
        }

        return $request->load('items.campaign', 'items.request');
    }

    /** Lo último que esa misma persona vio de esta campaña, para mostrarle qué cambió. Lo que vio otra persona no se le cuenta. */
    private static function lastSeen(Campaign $campaign, Approver $to): ?ApprovalItem
    {
        foreach (ApprovalItem::query()->with('request')->where('campaign_id', $campaign->id)->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get(['id', 'request_id', 'campaign_id', 'created_at']) as $item) {
            if ($item->request !== null && $to->is($item->request)) {
                return $item;
            }
        }

        return null;
    }
}
