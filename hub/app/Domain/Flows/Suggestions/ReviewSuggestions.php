<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Lo de todos los días con las mejoras de un negocio (0.89.0, docs/diseno/se-mantiene-solo.md §4; `igr:flows:suggest`): publica las que esperaban
 * a Meta, mide las aplicadas, retira las que ya no vienen al caso y, una vez por semana, busca la siguiente. Si el lunes falla, se busca el
 * martes.
 */
final class ReviewSuggestions
{
    private const TASK = 'flows.suggestions';

    public function __construct(private readonly DecideSuggestion $decide, private readonly MeasureSuggestion $measure, private readonly ProposeSuggestion $propose) {}

    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $this->finishWaiting($workspace);
        $about = fn (FlowSuggestion $s): array => ['workspace' => $workspace->id, 'suggestion' => $s->id];
        KeepGoing::each(self::TASK, FlowSuggestion::query()->where('status', FlowSuggestion::APPLIED)->whereNull('result_at')->get(), fn (FlowSuggestion $s) => $this->measure->handle($s, $now), $about);
        KeepGoing::each(self::TASK, FlowSuggestion::query()->whereIn('status', [FlowSuggestion::OPEN, FlowSuggestion::DRAFTED])->get(), fn (FlowSuggestion $s) => self::expire($s, $now), $about);

        $week = ProposeSuggestion::week($workspace, $now);
        $done = RedisKey::for($workspace->id, 'flows:suggested');
        if (Cache::get($done) !== $week && KeepGoing::run(self::TASK, fn () => $this->propose->handle($workspace, $now), ['workspace' => $workspace->id])) {
            Cache::put($done, $week, $now->addDays(8));
        }
    }

    /** Las que esperaban que Meta aprobara un mensaje. También corre cuando cambia el estado de una plantilla (`ActivateWaitingFlowsJob`). */
    public function finishWaiting(Workspace $workspace): void
    {
        KeepGoing::each(self::TASK, FlowSuggestion::query()->where('status', FlowSuggestion::WAITING)->get(), fn (FlowSuggestion $s) => $this->decide->finish($workspace, $s), fn (FlowSuggestion $s): array => ['workspace' => $workspace->id, 'suggestion' => $s->id]);
    }

    /** Cuatro semanas sin respuesta, o ya no se puede aplicar: publicaron otra versión o la archivaron. */
    private static function expire(FlowSuggestion $suggestion, CarbonImmutable $now): void
    {
        $flow = $suggestion->flow();
        $since = ($suggestion->status === FlowSuggestion::DRAFTED ? $suggestion->decided_at : $suggestion->created_at) ?? $now;
        if ($flow === null || $flow->status === Flow::ARCHIVED || $flow->current_version_id !== $suggestion->base_version_id || $since->lt($now->subDays(ProposeSuggestion::OPEN_DAYS))) {
            $suggestion->fill(['status' => FlowSuggestion::EXPIRED])->save();
        }
    }
}
