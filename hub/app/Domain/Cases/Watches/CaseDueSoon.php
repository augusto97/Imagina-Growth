<?php

declare(strict_types=1);

namespace App\Domain\Cases\Watches;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseEvents;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Watches\WatchedHorizon;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un caso que nadie ha respondido y se vence pronto (0.93.0). Cuenta como el plazo de los casos (`CaseDeadline`): en días hábiles, y desde las
 * nueve de la mañana de un día en que se trabaja. Al caso que nunca tuvo más días que esos no le toca: se acaba de abrir. Si le dan más tiempo,
 * vuelve a contar.
 */
final class CaseDueSoon implements WatchedHorizon
{
    public const KEY = 'case_due_soon';

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'case';
    }

    public function direction(): string
    {
        return self::BEFORE;
    }

    public function span(): array
    {
        return ['units' => ['days'], 'min' => 86400, 'max' => 10 * 86400, 'value' => 1, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return false;
    }

    public function available(Workspace $workspace): bool
    {
        return SupportCase::query()->exists();
    }

    /** `kinds`: solo los de esos tipos (`claim`, `return`…); vacío, todos. */
    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        $kinds = array_values(array_unique(array_filter((array) ($raw['kinds'] ?? []), is_string(...))));
        if (array_diff($kinds, CaseSettings::kinds($workspace)) !== []) {
            $errors['kinds'] = __('Uno de los tipos de caso que elegiste ya no se usa en tu negocio.');
        }
        sort($kinds);

        return ['kinds' => $kinds];
    }

    public function choices(Workspace $workspace): array
    {
        return ['kinds' => array_map(fn (string $kind): array => ['value' => $kind, 'label' => mb_ucfirst(CaseTexts::kind($kind))], array_values(CaseSettings::kinds($workspace)))];
    }

    public function alongside(Workspace $workspace): array
    {
        return [['text' => __('La app ya le avisa a quien tiene el caso 3 días hábiles antes de que se venza, el día antes y cuando se vence.'), 'action' => null, 'path' => null]];
    }

    public function data(): array
    {
        return ['caso'];
    }

    public function like(): string
    {
        return 'case.opened';
    }

    /** El final del día hábil que está a esos días de la última mañana en que se trabajó. */
    public function horizon(Workspace $workspace, int $seconds, CarbonImmutable $at): CarbonImmutable
    {
        $local = CaseDeadline::local($workspace, $at);
        $day = $local->hour < CaseDeadline::HOUR ? $local->subDay() : $local;
        while (! CaseDeadline::works($workspace, $day)) {
            $day = $day->subDay();
        }

        return CaseDeadline::due($workspace, $day, intdiv($seconds, 86400));
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = DB::table('support_cases')->where('support_cases.workspace_id', $workspace->id)->whereIn('support_cases.status', SupportCase::OPEN)
            ->where('support_cases.due_at', '>', now())->whereNotNull('support_cases.contact_id');
        ContactRelationship::onlyBusiness($query, 'support_cases.contact_id');
        $kinds = array_values(array_filter((array) ($settings['kinds'] ?? []), is_string(...)));
        if ($kinds !== []) {
            $query->whereIn('support_cases.kind', $kinds);
        }
        if ($only !== null) {
            $query->whereIn('support_cases.id', $only);
        }
        // Los días que tuvo: los del plazo con el que se abrió o, si después se los cambiaron, los que van desde que se abrió.
        $given = 'IF(support_cases.first_due_at IS NULL, support_cases.days, DATEDIFF(support_cases.due_at, COALESCE(support_cases.reopened_at, support_cases.created_at)))';

        // `born` es una fecha de la que faltan justo esos días menos un segundo: así solo entra el que tuvo más días que los de la regla.
        return $query->select(['support_cases.id as thing_id', 'support_cases.contact_id', 'support_cases.due_at as since'])
            ->selectRaw("DATE_ADD(DATE_SUB(support_cases.due_at, INTERVAL {$given} DAY), INTERVAL 1 SECOND) AS born, NULL AS site_id");
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $cases = SupportCase::query()->whereKey($ids)->get();
        $orders = Order::query()->whereKey($cases->pluck('order_id')->filter()->unique()->all())->pluck('external_id', 'id');
        $out = [];
        foreach ($cases as $case) {
            $order = $case->order_id !== null ? $orders->get($case->order_id) : null;
            $out[$case->id] = CaseEvents::props($case, is_string($order) ? $order : null);
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('un caso se venza en :time, contando solo los días hábiles', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('El caso se vencía en :time', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('support_cases')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'resolved_at', 'cancelled_at', 'due_at']);
        if ($row === null) {
            return null;
        }

        return match (true) {
            $row->status === 'resolved' => ['case_answered', $row->resolved_at !== null ? (string) $row->resolved_at : null],
            $row->status === 'cancelled' => ['case_cancelled', $row->cancelled_at !== null ? (string) $row->cancelled_at : null],
            (string) $row->due_at !== $since->utc()->toDateTimeString() => ['case_more_time', null],
            default => ['case_due', (string) $row->due_at],
        };
    }
}
