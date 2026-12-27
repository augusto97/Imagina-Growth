<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Campaigns\Actions\ApproveCampaign;
use App\Domain\Campaigns\Actions\DeleteCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\Fixes\Campaign\CampaignProposal;
use App\Domain\Home\Brief\Fixes\Campaign\CampaignProposals;
use App\Domain\Home\Brief\Fixes\Campaign\CampaignTime;
use App\Domain\Home\Brief\Fixes\Campaign\CampaignTrial;
use App\Domain\Home\Brief\Fixes\Campaign\CampaignWay;
use App\Domain\Home\Brief\Fixes\Campaign\CampaignWords;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Intelligence\Ai\Features\Outreach\OutreachEmailWriter;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Insights\Actions\ReopenInsight;
use App\Domain\Intelligence\Insights\Actions\RunInsightAction;
use App\Domain\Intelligence\Insights\Support\CampaignChannel;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * La campaña lista para aprobar (`fix.kind: campaign`; 0.89.0, docs/diseno/se-mantiene-solo.md §2.4): a cuántas personas les llega, el
 * mensaje como lo verán, cuánto cuesta y cuándo sale. «Aprobar» la deja programada para la próxima hora permitida, con la misma revisión de
 * siempre; «Cambiar» deja el borrador con todo puesto y abre el editor; quien no envía campañas se la deja a quien administra. Si en el negocio
 * toda campaña necesita aprobación (0.94.0), aprobarla aquí es esa misma aprobación: quien no aprueba la deja lista y la pide.
 *
 * - **Por dónde:** el canal que el negocio tiene y que de verdad les llega; con los dos, se puede cambiar.
 * - **El texto del correo** lo escribe la IA una vez, al abrir la hoja (`OutreachEmailWriter`), y queda guardado para todo el equipo; sin IA,
 *   el de la galería. **Por WhatsApp**, solo una plantilla que Meta ya aprobó; si no la hay, se ofrece mandarla a revisión.
 * - **Abrir la hoja no crea ni envía nada** (`CampaignTrial`).
 */
final class CampaignFix implements FixHandler
{
    /** Con la IA ocupada o caída queda el texto de la galería; pasado este rato se intenta otra vez al abrirla. */
    private const RETRY_MINUTES = 10;

    /** Lo que no se arregla intentándolo de nuevo: la IA no logró escribirlo sin inventar. */
    private const FINAL = ['numbers', 'rules'];

    public function __construct(
        private readonly CampaignProposals $proposals,
        private readonly CampaignTrial $trial,
        private readonly OutreachEmailWriter $writer,
        private readonly AiAvailability $ai,
        private readonly ApproveCampaign $approve,
        private readonly DeleteCampaign $delete,
        private readonly RunInsightAction $insights,
        private readonly ReopenInsight $reopen,
        private readonly InstallLibraryTemplate $install,
        private readonly RecordAuditLog $audit,
    ) {}

    public function handles(BriefPoint $point): bool
    {
        return $point->fix['kind'] === 'campaign' && CampaignProposals::understands($point->fix['payload'] ?? []);
    }

    public function sheet(Workspace $workspace, BriefPoint $point, FixRequest $request): FixSheet
    {
        $proposal = $this->proposals->for($workspace, $point->fix['payload'] ?? [], $request->context);
        $ways = $proposal === null || $proposal->existing !== null ? [] : CampaignWay::all($workspace, $proposal);
        if ($proposal === null || $ways === []) {
            return new FixSheet(title: $point->title, blocked: match (true) {
                $proposal === null => ['text' => __('brief.campaign.blocked.gone'), 'action' => ['label' => __('brief.fix.see'), 'to' => $point->fix['to']]],
                $proposal->existing !== null => ['text' => __('brief.campaign.blocked.exists', ['name' => $proposal->name]), 'action' => ['label' => __('brief.campaign.open'), 'to' => 'campanas/'.$proposal->existing]],
                default => ['text' => __('brief.campaign.blocked.no_channel'), 'action' => CampaignChannel::connect()],
            });
        }
        $time = CampaignTime::next($workspace, $proposal->on, $request->context->now);
        [$way, $text, $review] = $this->choose($workspace, $proposal, $ways, $time, $request);
        $who = $review['compliance'];
        $can = $request->can('manageMarketing');
        $asks = $can && self::asks($workspace, $request);

        return new FixSheet(
            title: __('brief.campaign.title.'.$way->channel, ['about' => $proposal->about]),
            summary: $point->title,
            figures: CampaignWords::figures($review, $time, $way->channel, $request->context->now),
            preview: $review['preview'],
            choices: count($ways) < 2 ? [] : [['name' => 'channel', 'label' => __('brief.campaign.channel.label'), 'value' => $way->channel,
                'options' => array_map(fn (CampaignWay $w) => ['value' => $w->channel, 'label' => __('brief.campaign.channel.'.$w->channel)], $ways)]],
            notes: [...($text['source'] === 'ai' ? [__('brief.campaign.notes.ai')] : []), ...CampaignWords::notes($who, $proposal->expected)],
            blocked: self::blocked($way, $who, $proposal, $can),
            approve: $can && ! $asks ? ['label' => __('brief.fix.approve')] : null,
            edit: $can ? ['label' => __($asks ? 'brief.campaign.ask' : 'brief.fix.edit')] : null,
            request: $can ? null : ['label' => __('brief.fix.request')],
            watch: ['people' => (int) $who['will_receive'], 'cost' => (float) $review['cost']['total_usd'], 'when' => $time->mark(), 'channel' => $way->channel,
                'message' => substr(sha1((string) json_encode([$way->key, $way->template?->body_text, $text['copy']])), 0, 16)],
            tolerance: $who['estimated'] ? 0.05 : 0.02,
            data: ['proposal' => $proposal, 'way' => $way, 'copy' => $text['copy'], 'time' => $time, 'review' => $review],
            keep: $way->channel === 'email' ? ['text' => ['copy' => $text['ai'], 'source' => $text['source'], 'reason' => null, 'at' => now()->toIso8601String()]] : [],
            writing: $text['writing'],
        );
    }

    public function act(string $mode, Workspace $workspace, BriefPoint $point, FixRequest $request, FixSheet $sheet): FixResult
    {
        $request->authorize('manageMarketing');

        return match ($mode) {
            'approve' => $this->create($workspace, $request, $sheet, true),
            'edit' => $this->create($workspace, $request, $sheet, false),
            default => $this->submit($workspace, $request, $sheet),
        };
    }

    /** ¿Tiene que pedirle a alguien que la apruebe? (0.94.0, `ApprovalRule`) */
    private static function asks(Workspace $workspace, FixRequest $request): bool
    {
        return ApprovalRule::required($workspace) && ! ApprovalRule::approves($workspace, $request->user->id);
    }

    public function undo(Workspace $workspace, HomeBriefFix $done, FixRequest $request): string
    {
        $request->authorize('manageMarketing');
        $refs = (array) ($done->result['refs'] ?? []);
        $campaign = Campaign::query()->find((string) ($refs['campaign'] ?? ''));

        return $this->alone($workspace, is_string($refs['calendar'] ?? null) ? $refs['calendar'] : null, fn (): string => DB::transaction(function () use ($workspace, $refs, $campaign, $request): string {
            // Solo mientras espera su hora y nadie la haya tocado: al cambiarla deja de estar programada, y ya no es la que se aprobó aquí.
            if ($campaign === null || ! $campaign->moveTo(Campaign::DRAFT, [Campaign::SCHEDULED])) {
                throw ValidationException::withMessages(['key' => __('brief.campaign.errors.undo')]);
            }
            $this->delete->handle($campaign->refresh(), $request->user->id);
            if (is_string($refs['calendar'] ?? null)) {
                self::remember($workspace, $refs['calendar'], null);
            }
            $insight = is_string($refs['insight'] ?? null) ? Insight::query()->find($refs['insight']) : null;
            if ($insight !== null) {
                $this->reopen->handle($workspace, $insight);
            }

            return __('brief.campaign.undone');
        }));
    }

    /**
     * Por dónde sale: la que se eligió o la primera que de verdad les llega (como mucho se miran las dos).
     *
     * @param  non-empty-list<CampaignWay>  $ways
     * @return array{0: CampaignWay, 1: array{copy: array<string, string>, ai: array<string, string>, source: string|null, writing: bool}, 2: array{cost: array<string, mixed>, compliance: array<string, mixed>, preview: array<string, mixed>|null}}
     */
    private function choose(Workspace $workspace, CampaignProposal $proposal, array $ways, CampaignTime $time, FixRequest $request): array
    {
        $asked = array_values(array_filter($ways, fn (CampaignWay $w) => $w->channel === $request->text('channel')));
        // Primero las que ya se pueden enviar: un WhatsApp que Meta no ha aprobado no le gana a un correo listo.
        $list = $asked !== [] ? $asked : [...array_filter($ways, fn (CampaignWay $w) => $w->issue === null), ...array_filter($ways, fn (CampaignWay $w) => $w->issue !== null)];
        $first = null;
        foreach ($list as $way) {
            $text = $this->text($workspace, $proposal, $way, $request);
            $option = [$way, $text, $this->trial->run($workspace, $proposal, $way, $text['copy'], $time->at)];
            if ($option[2]['compliance']['will_receive'] > 0) {
                return $option;
            }
            $first ??= $option;
        }

        return $first ?? throw ValidationException::withMessages(['channel' => __('brief.campaign.blocked.no_channel')]);
    }

    /**
     * El texto del correo: el que ya se escribió, el de la IA si la hoja lo pide (`write`) o el de la galería. Mientras espera aprobación no
     * se vuelve a escribir: se aprueba el que se vio.
     *
     * @return array{copy: array<string, string>, ai: array<string, string>, source: string|null, writing: bool} `writing`: falta que la IA lo escriba
     */
    private function text(Workspace $workspace, CampaignProposal $proposal, CampaignWay $way, FixRequest $request): array
    {
        $as = fn (array $ai, ?string $source, bool $writing = false): array => ['copy' => array_replace($proposal->copy, $ai), 'ai' => $ai, 'source' => $source, 'writing' => $writing];
        if ($way->channel !== 'email') {
            return ['copy' => [], 'ai' => [], 'source' => null, 'writing' => false];
        }
        $kept = $request->stored->kept('text');
        $waiting = $request->stored->status === HomeBriefFix::REQUESTED;
        if (is_array($kept) && ($waiting || ! self::stale($kept))) {
            return $as((array) $kept['copy'], (string) $kept['source']);
        }
        if ($waiting || ! $request->can('useAi') || $this->ai->blocked($workspace->id)) {
            return $as([], null);
        }
        if (($request->input['write'] ?? false) !== true) {
            return $as([], null, true);
        }
        $industry = is_string($workspace->getAttribute('industry')) ? $workspace->getAttribute('industry') : null;
        $base = array_replace(TemplateLibrary::copy(TemplateLibrary::entry($way->key) ?? [], $industry, TemplateLibrary::servicesFor($workspace, $way->key)), $proposal->copy);
        $written = $this->writer->write($workspace, $proposal->purpose, $base);
        $request->stored->keep('text', $written + ['at' => now()->toIso8601String()]);

        return $as($written['copy'], $written['source']);
    }

    /** @param array<string, mixed> $kept */
    private static function stale(array $kept): bool
    {
        return $kept['source'] !== 'ai' && ! in_array($kept['reason'] ?? null, self::FINAL, true) && CarbonImmutable::parse((string) $kept['at'])->addMinutes(self::RETRY_MINUTES)->isPast();
    }

    /**
     * Por qué no se puede aprobar todavía, y lo que lo destraba.
     *
     * @param  array<string, mixed>  $who
     * @return array{text: string, action?: array{label: string, to?: string, mode?: string}|null}|null
     */
    private static function blocked(CampaignWay $way, array $who, CampaignProposal $proposal, bool $can): ?array
    {
        $group = $proposal->group !== null ? ['label' => __('brief.campaign.group'), 'to' => $proposal->group] : null;
        $code = $way->issue['code'] ?? null;

        return match (true) {
            (int) $who['audience'] === 0 => ['text' => __('brief.campaign.blocked.empty'), 'action' => $group],
            (int) $who['will_receive'] === 0 => ['text' => __('brief.campaign.blocked.nobody', ['reasons' => CampaignWords::out($who, $way->channel)]), 'action' => $group],
            $code === WhatsAppApproval::NOT_LINKED => ['text' => __('brief.campaign.meta.missing'), 'action' => $can ? ['label' => __('brief.campaign.meta.submit'), 'mode' => 'submit_template'] : null],
            $code === WhatsAppApproval::PENDING => ['text' => __('brief.campaign.meta.pending')],
            $code !== null => ['text' => (string) ($way->issue['message'] ?? ''), 'action' => $way->template !== null ? ['label' => __('brief.campaign.meta.see'), 'to' => 'plantillas/'.$way->template->publicId()] : null],
            $who['message_issues'] !== [] => ['text' => implode(' ', array_unique(array_column($who['message_issues'], 'message')))],
            default => null,
        };
    }

    /** La campaña igual a la que se vio: programada (con «Deshacer») o en borrador para cambiarla en el editor. */
    private function create(Workspace $workspace, FixRequest $request, FixSheet $sheet, bool $approve): FixResult
    {
        /** @var array{proposal: CampaignProposal, way: CampaignWay, copy: array<string, string>, time: CampaignTime, review: array{cost: array<string, mixed>, compliance: array<string, mixed>}} $data */
        $data = $sheet->data;
        ['proposal' => $proposal, 'way' => $way, 'copy' => $copy, 'time' => $time, 'review' => $review] = $data;
        $user = $request->user;
        $campaign = $this->alone($workspace, $proposal->calendar, fn (): Campaign => DB::transaction(function () use ($workspace, $proposal, $way, $copy, $time, $review, $user, $approve): Campaign {
            // Si Meta no deja escribirles a todas el mismo día, sale repartida, como lo dice la hoja.
            $perDay = $review['compliance']['meta_limit']['per_day'] ?? null;
            // La que se va a cambiar sale apenas la apruebe en el editor: con una hora fija se le pasaría mientras escribe.
            $campaign = CampaignTrial::create($workspace, $proposal, $way, $copy, ! $approve && $time->soon ? null : $time->at, $user->id, $perDay);
            if ($perDay !== null) {
                $review['compliance']['meta_limit']['spread'] = true;
            }
            $campaign->forceFill(['cost_estimate' => $review['cost'], 'compliance_check' => $review['compliance']])->save();
            $this->audit->handle('campaign.created', $campaign, ['name' => $campaign->name, 'channel' => $campaign->channel, 'source' => 'brief'], $workspace->id, null, $user->id);
            if ($approve) {
                $campaign = $this->approve->handle($workspace, $campaign, $user->id);
            }
            if ($proposal->calendar !== null) {
                self::remember($workspace, $proposal->calendar, $campaign->id);
            }
            if ($proposal->insight !== null) {
                $this->insights->complete($proposal->insight, 'campaign_created', ['campaigns' => [$campaign->id]]);
            }

            return $campaign;
        }));
        $to = 'campanas/'.$campaign->publicId();
        // La recomendación se cierra sola; de otra fuente no se sabe si se entera de que ya quedó.
        $hide = $proposal->insight === null ? 30 : 0;
        if (! $approve) {
            return new FixResult(FixResult::DONE, __('brief.campaign.drafted'), $to.'/editar?paso='.(self::asks($workspace, $request) ? 'review&pedir=1' : 'message'), __('brief.campaign.open'), go: true, hideDays: $hide);
        }

        return new FixResult(
            FixResult::DONE, __('brief.campaign.approved', ['when' => $time->words($request->context->now), 'who' => Str::lcfirst($sheet->figures[0]['value'])]), $to, __('brief.campaign.open'),
            undo: true, refs: array_filter(['campaign' => $campaign->id, 'calendar' => $proposal->calendar, 'insight' => $proposal->insight?->id]), hideDays: $hide,
        );
    }

    /** Manda a revisión de Meta el WhatsApp que falta: lo pide la persona, nunca sale solo. */
    private function submit(Workspace $workspace, FixRequest $request, FixSheet $sheet): FixResult
    {
        /** @var CampaignWay $way */
        $way = $sheet->data['way'];
        $sent = $this->install->handle($workspace, $way->key, null, $request->user->id)['whatsapp'] ?? null;
        $status = strtoupper((string) ($sent['wa_status'] ?? ''));

        return match (true) {
            $status === 'APPROVED' => new FixResult(FixResult::PENDING, __('brief.campaign.meta.approved')),
            in_array($status, ['PENDING', 'IN_APPEAL'], true) => new FixResult(FixResult::PENDING, __('brief.campaign.meta.sent')),
            default => throw ValidationException::withMessages(['mode' => (string) ($sent['message'] ?? __('brief.campaign.meta.failed'))]),
        };
    }

    /**
     * Una campaña por fecha del calendario, también si alguien la crea a la vez desde el calendario (`CreateCalendarCampaign`, el mismo candado).
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    private function alone(Workspace $workspace, ?string $calendar, Closure $do): mixed
    {
        return $calendar === null ? $do() : Cache::lock('igr:calendar-campaign:'.$workspace->id.':'.$calendar, 60)->block(10, $do);
    }

    /** Anota (o quita) la campaña de esa fecha donde la busca el calendario comercial. */
    private static function remember(Workspace $workspace, string $calendar, ?string $campaignId): void
    {
        $workspace->refresh();
        $settings = (array) ($workspace->settings ?? []);
        $settings['calendar_campaigns'] = array_filter([...(array) ($settings['calendar_campaigns'] ?? []), $calendar => $campaignId]);
        $workspace->forceFill(['settings' => $settings])->save();
    }
}
