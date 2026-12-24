<?php

declare(strict_types=1);

namespace App\Domain\Cases\Brief;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\Sources\OwnPoint;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los casos en «Para hoy» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.8): los que se vencieron sin resolver y los que se vencen hoy, de los que
 * ve cada quien (`CaseAccess`). Es un solo punto: con alguno vencido, los de hoy van en su motivo. La cifra es la de la lista que abre; si es uno
 * solo, lo abre de una vez.
 */
final class CaseBriefSource implements BriefSource
{
    public function __construct(private readonly CaseList $cases) {}

    public function group(): string
    {
        return 'cases';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        if (! $context->role->can('useInbox')) {
            return [];
        }
        [$user, $all] = [(string) $context->userId, $context->role->can('viewAllContacts')];
        $late = $this->cases->late($workspace, $user, $all);
        $today = $this->cases->filtered($workspace, ['state' => 'soon', 'days' => 0, 'q' => ''], $user, $all)
            ->where('support_cases.due_at', '<=', CaseDeadline::endOf($workspace, CaseDeadline::local($workspace, now())->toDateString()));
        $due = $today->clone()->reorder()->count();

        return match (true) {
            $late['count'] > 0 => [$this->late($workspace, $late['count'], $late['cases'][0], $due)],
            $due > 0 => [$this->today($due, $due === 1 ? $today->first() : null)],
            default => [],
        };
    }

    private function late(Workspace $workspace, int $count, SupportCase $oldest, int $today): BriefPoint
    {
        $why = trans_choice('brief.points.cases_late.why', $count, ['number' => $oldest->number, 'day' => CaseTexts::day($workspace, $oldest->due_at)]);

        return OwnPoint::make('cases_late', $this->group(), BriefPoint::LOSING, self::to('late', $count === 1 ? $oldest : null), $count,
            why: $today > 0 ? $why.' '.trans_choice('brief.points.cases_late.why_today', $today) : $why, dismissible: false);
    }

    private function today(int $count, ?SupportCase $only): BriefPoint
    {
        return OwnPoint::make('cases_today', $this->group(), BriefPoint::LOSING, self::to('soon', $only), $count,
            why: trans_choice('brief.points.cases_today.why', $count, ['number' => (string) $only?->number]), dismissible: false);
    }

    /** @return array{kind: string, to: string} */
    private static function to(string $state, ?SupportCase $case): array
    {
        return ['kind' => 'link', 'to' => 'casos?estado='.$state.($case !== null ? '&caso='.$case->publicId() : '')];
    }
}
