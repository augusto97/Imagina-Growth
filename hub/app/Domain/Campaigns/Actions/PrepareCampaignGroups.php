<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * Los grupos de una campaña justo antes de fijar a quién le llega (0.78.0, modulos.md M10):
 *
 * - Si falta uno (lo borraron), no sale: sin el grupo que se excluía le llegaría a quien no debía. Vuelve a borrador y se avisa.
 * - Los que se arman solos se calculan otra vez: «sin comprar hace 30 días» cambia con las horas, no solo con los eventos. Si
 *   el cálculo falla o tarda demasiado, vale la última lista (la de anoche, al día con cada evento).
 */
final class PrepareCampaignGroups
{
    /** Un grupo calculado hace menos de estos minutos está al día. */
    private const FRESH_MINUTES = 10;

    /** Segundos que se dedican a recalcular: la campaña no espera más por un grupo pesado. */
    private const BUDGET = 60;

    public function __construct(private readonly RecomputeSegment $recompute, private readonly RecordAuditLog $audit) {}

    /** @return bool si la campaña puede salir */
    public function handle(Workspace $workspace, Campaign $campaign): bool
    {
        $missing = AudienceQuery::missing($campaign->audience ?? []);
        if ($missing !== null) {
            $this->backToDraft($workspace, $campaign, $missing);

            return false;
        }
        $started = microtime(true);
        $due = Segment::query()->whereKey(AudienceQuery::segmentIds($campaign->audience ?? []))->where('kind', Segment::KIND_DYNAMIC)->whereNotNull('definition')
            ->where(fn ($q) => $q->whereNull('last_computed_at')->orWhere('last_computed_at', '<', now()->subMinutes(self::FRESH_MINUTES)))->get();
        foreach ($due as $segment) {
            if (microtime(true) - $started > self::BUDGET) {
                break;
            }
            try {
                $this->recompute->handle($segment);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return true;
    }

    /** La lista no se pudo armar tras varios intentos (0.84.0): vuelve a borrador en vez de quedarse «Preparando…» para siempre. */
    public function giveUp(Workspace $workspace, Campaign $campaign): void
    {
        $this->backToDraft($workspace, $campaign, __('No pudimos armar la lista de personas. Ábrela, revisa a quién va y apruébala otra vez.'),
            'campaign.not_prepared', __('«:name» no salió: no pudimos prepararla', ['name' => $campaign->name]));
    }

    private function backToDraft(Workspace $workspace, Campaign $campaign, string $message, string $kind = 'campaign.group_missing', ?string $title = null): void
    {
        // Si alguien la canceló, la pausó o la editó mientras tanto, manda eso.
        if (! $campaign->moveTo(Campaign::DRAFT, [Campaign::SCHEDULED, Campaign::PREPARING], ['compliance_check' => null])) {
            return;
        }
        $this->audit->handle($kind, $campaign, [], $workspace->id);
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: $kind, group: 'connections', title: $title ?? __('«:name» no salió: le falta un grupo', ['name' => $campaign->name]), body: $message,
            path: 'campanas/'.$campaign->publicId().'/editar', dedupe: $kind.':'.$campaign->id.':'.now()->format('YmdHi'),
            subjectType: 'campaign', subjectId: $campaign->id, userIds: array_values(array_filter([(string) $campaign->created_by])),
        ));
    }
}
