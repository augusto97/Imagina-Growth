<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowHealthCheck;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El aviso de que una automatización dejó de enviar (0.89.0): **uno** a quienes administran, en la campana, por cada revisión que encuentra
 * alguna nueva. Las que pararon por lo mismo se dicen juntas, con cuántas esperan por eso; la que se suma después a una causa que ya se avisó
 * no avisa otra vez. Cuando ninguna de las de un aviso sigue parada, el aviso se quita solo.
 */
final class FlowHealthNotices
{
    private const SUBJECT = 'flow_health';

    /** Cuántas causas distintas se cuentan en el aviso; las demás se ven en la lista. */
    private const TOLD = 3;

    public function handle(Workspace $workspace, CarbonImmutable $now): void
    {
        $groups = [];
        $alive = [];
        foreach (FlowHealthCheck::query()->where('state', FlowHealth::STOPPED)->orderBy('flow_id')->get() as $check) {
            $groups[$check->shared_key ?? 'flow:'.$check->flow_id][] = $check;
            $alive[] = $check->notice_id;
        }
        Notice::query()->where('subject_type', self::SUBJECT)->whereNotIn('subject_id', array_values(array_unique(array_filter($alive))))->delete();

        $new = [];
        foreach ($groups as $same) {
            $told = array_values(array_filter(array_map(fn (FlowHealthCheck $c): ?string => $c->notice_id, $same)))[0] ?? null;
            $alarm = array_values(array_filter($same, fn (FlowHealthCheck $c): bool => $c->alarm))[0] ?? null;
            if ($told !== null) {
                self::told(array_filter($same, fn (FlowHealthCheck $c): bool => $c->noticed_at === null), $told, $now);
            } elseif ($alarm !== null) {
                $new[] = ['check' => $alarm, 'same' => $same];
            }
        }
        if ($new === []) {
            return;
        }
        $id = strtoupper((string) Str::ulid());
        DB::transaction(function () use ($workspace, $now, $new, $id): void {
            self::told(array_merge(...array_column($new, 'same')), $id, $now);
            $notice = $this->notice($workspace, $new, $id, $now);
            if ($notice !== null) {
                DeliverTeamNotice::for($workspace, $notice);
            }
        });
    }

    /** @param  array<int, FlowHealthCheck>  $checks */
    private static function told(array $checks, string $noticeId, CarbonImmutable $now): void
    {
        FlowHealthCheck::query()->whereKey(array_map(fn (FlowHealthCheck $c): string => $c->flow_id, array_values($checks)))->update(['noticed_at' => $now, 'notice_id' => $noticeId]);
    }

    /** @param  non-empty-list<array{check: FlowHealthCheck, same: list<FlowHealthCheck>}>  $new  por cada causa, la que la cuenta y todas las que pararon por eso */
    private function notice(Workspace $workspace, array $new, string $id, CarbonImmutable $now): ?TeamNotice
    {
        $flows = Flow::query()->whereKey(array_map(fn (FlowHealthCheck $c): string => $c->flow_id, array_merge(...array_column($new, 'same'))))->get()->keyBy('id');
        $timezone = (string) ($workspace->timezone ?: 'America/Bogota');
        $told = [];
        foreach ($new as ['check' => $check, 'same' => $same]) {
            $flow = $flows->get($check->flow_id);
            if ($flow !== null) {
                $told[] = ['flow' => $flow, 'count' => count($same)]
                    + FlowHealthText::cause($flow, (string) $check->cause, (array) $check->facts, $check->since !== null ? CarbonImmutable::instance($check->since) : null, $timezone, $now, kept: true);
            }
        }
        if ($told === []) {
            return null;
        }
        $first = $told[0];
        $count = $flows->count();
        $body = count($told) === 1
            ? trim($first['message'].' '.$first['hint'])
            : implode(' ', array_map(fn (array $t): string => $t['count'] > 1 ? $t['message'] : __('«:name»: :message', ['name' => $t['flow']->name, 'message' => $t['message']]), array_slice($told, 0, self::TOLD)));

        return new TeamNotice(
            kind: 'flow.stopped', group: 'connections',
            title: match (true) {
                $count === 1 => __('«:name» dejó de enviar', ['name' => $first['flow']->name]),
                count($told) === 1 => __(':count automatizaciones dejaron de enviar por lo mismo', ['count' => $count]),
                default => __(':count automatizaciones dejaron de enviar', ['count' => $count]),
            },
            body: $body,
            path: $count === 1 ? 'flujos/'.$first['flow']->publicId() : 'flujos?estado='.FlowHealth::STOPPED,
            dedupe: 'flow.stopped:'.$id,
            subjectType: self::SUBJECT, subjectId: $id,
        );
    }
}
