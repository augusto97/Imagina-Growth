<?php

declare(strict_types=1);

namespace App\Domain\Agency\Reports;

use App\Domain\Agency\Mail\MonthlyReportMail;
use App\Domain\Agency\Models\MonthlyReport;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * El reporte mensual con marca (M22): hechos → resumen (IA validada o
 * plantilla) → PDF → correo a los dueños del espacio de trabajo. Uno por mes y
 * espacio de trabajo (`monthly_reports` único por periodo); regenerarlo
 * reemplaza el anterior.
 *
 * Antes de terminar el mes es un borrador (0.76.0): se ve, pero no sale solo y para mandarlo a mano hay que confirmarlo.
 * Terminado el mes, el que se armó a medias se rehace antes de enviarlo y no cuenta como enviado aunque se haya mandado.
 */
final class MonthlyReports
{
    public function __construct(
        private readonly MonthlyReportFacts $facts,
        private readonly MonthlyReportSummary $summary,
        private readonly MonthlyReportPdf $pdf,
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
    ) {}

    /** El mes que se reporta hoy: el anterior, en la zona horaria del espacio de trabajo. */
    public static function lastMonth(Workspace $workspace, ?CarbonImmutable $now = null): CarbonImmutable
    {
        [$from] = MoneyGenerated::month($workspace, $now);

        return $from->subMonth();
    }

    /** El primer día de un mes AAAA-MM en la zona horaria del espacio de trabajo. */
    public static function start(Workspace $workspace, string $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month.'-01 00:00:00', (string) ($workspace->timezone ?: 'America/Bogota'));
    }

    /** ¿El mes (AAAA-MM) todavía no termina en la zona horaria del espacio de trabajo? */
    public static function inProgress(Workspace $workspace, string $month): bool
    {
        return CarbonImmutable::now()->lt(self::start($workspace, $month)->addMonth());
    }

    /**
     * Hasta qué día tiene datos (AAAA-MM-DD) un reporte armado antes de terminar su mes; null si está completo. Los de
     * antes de la 0.76.0 no lo guardaban: cuenta el día en que se enviaron o se crearon.
     */
    public static function dataUntil(MonthlyReport $report, Workspace $workspace): ?string
    {
        $period = (array) (((array) $report->facts)['periodo'] ?? []);
        if (array_key_exists('datos_hasta', $period)) {
            return is_string($period['datos_hasta']) ? $period['datos_hasta'] : null;
        }
        $start = self::start($workspace, $report->period->format('Y-m'));
        $made = ($report->sent_at ?? $report->created_at)?->toImmutable();

        return $made !== null && $made->lt($start->addMonth()) ? $made->setTimezone($start->getTimezone())->toDateString() : null;
    }

    /** ¿El cliente ya recibió el reporte completo del mes? Un borrador que se mandó a medias no cuenta. */
    public static function delivered(?MonthlyReport $report, Workspace $workspace): bool
    {
        return $report?->sent_at !== null && self::dataUntil($report, $workspace) === null;
    }

    /** ¿Se armó a medias y el mes ya terminó? Hay que rehacerlo antes de mostrarlo o mandarlo como el del mes. */
    public static function outdated(MonthlyReport $report, Workspace $workspace): bool
    {
        return self::dataUntil($report, $workspace) !== null && ! self::inProgress($workspace, $report->period->format('Y-m'));
    }

    public function generate(Workspace $workspace, CarbonImmutable $period, bool $force = false): MonthlyReport
    {
        return $this->current->run($workspace, function () use ($workspace, $period, $force): MonthlyReport {
            [$from] = MoneyGenerated::month($workspace, $period);
            $existing = MonthlyReport::query()->whereDate('period', $from->toDateString())->first();
            if ($existing !== null && ! $force && ! self::outdated($existing, $workspace)) {
                return $existing;
            }
            $partial = $existing !== null && self::dataUntil($existing, $workspace) !== null;
            $facts = $this->facts->build($workspace, $from);
            $draft = is_string(((array) $facts['periodo'])['datos_hasta'] ?? null);
            // El resumen de un borrador va sin IA: el texto del mes se escribe una vez, con las cifras completas.
            $summary = $draft
                ? ['text' => MonthlyReportSummary::template($facts), 'source' => 'fallback', 'validation' => []]
                : $this->summary->write($workspace->id, $facts);

            $report = $existing ?? new MonthlyReport(['workspace_id' => $workspace->id, 'period' => $from->toDateString()]);
            $report->fill([
                'facts' => $facts + ['validacion' => array_intersect_key($summary['validation'], array_flip(['ok', 'fallback_reason', 'unknown', 'attempts']))],
                'summary' => $summary['text'],
                'summary_source' => $summary['source'],
            ] + ($partial && ! $draft ? ['sent_at' => null, 'recipients' => null] : []))->save();
            $report->forceFill(['pdf_path' => $this->pdf->render($workspace, $report)])->save();

            return $report;
        });
    }

    /**
     * Envía el reporte a los dueños (los que no lo desactivaron en sus avisos). Con el mes sin terminar no sale
     * (`draft`) salvo que la persona lo haya confirmado (`$confirmedDraft`); el que se armó a medias se rehace antes.
     *
     * @return array{status: string, count: int}
     */
    public function send(Workspace $workspace, MonthlyReport $report, bool $force = false, ?string $userId = null, bool $confirmedDraft = false): array
    {
        $month = $report->period->format('Y-m');
        if (self::inProgress($workspace, $month)) {
            if (! $confirmedDraft) {
                return ['status' => 'draft', 'count' => 0];
            }
            // Lo que se confirma son los datos de hasta hoy: el de otro día (o de antes de la 0.76.0) se rehace.
            if ((((array) $report->facts)['periodo']['datos_hasta'] ?? null) !== CarbonImmutable::now(self::start($workspace, $month)->getTimezone())->toDateString()) {
                $report = $this->generate($workspace, self::start($workspace, $month), true);
            }
        } elseif (self::outdated($report, $workspace)) {
            $report = $this->generate($workspace, self::start($workspace, $month));
        }
        if ($report->sent_at !== null && ! $force) {
            return ['status' => 'already_sent', 'count' => (int) ($report->recipients['count'] ?? 0)];
        }
        $owners = self::recipients($workspace);
        foreach ($owners as $user) {
            Mail::to($user->email)->locale(WorkspaceLocale::of($workspace))
                ->queue(new MonthlyReportMail($workspace->id, $report->id, $user->name));
        }
        $report->forceFill([
            'sent_at' => $owners->isEmpty() ? $report->sent_at : now(),
            'recipients' => [
                'count' => $owners->count(),
                'users' => $owners->map(fn (User $u) => $u->publicId())->values()->all(),
                'masked' => $owners->map(fn (User $u) => Pii::maskEmail((string) $u->email))->values()->all(),
            ],
        ])->save();
        $this->audit->handle($force ? 'agency.report_resent' : 'agency.report_sent', $report, ['period' => $month, 'recipients' => $owners->count()]
            + ($confirmedDraft && self::dataUntil($report, $workspace) !== null ? ['draft' => true] : []), $workspace->id, null, $userId);

        return ['status' => $owners->isEmpty() ? 'no_recipients' : 'sent', 'count' => $owners->count()];
    }

    /**
     * Los dueños que reciben un informe (`monthly_report` o `weekly_report`): los que no lo apagaron en sus avisos.
     *
     * @return Collection<int, User>
     */
    public static function recipients(Workspace $workspace, string $notification = 'monthly_report'): Collection
    {
        return $workspace->users()->withPivot('notifications')->wherePivot('role', WorkspaceRole::Owner->value)->get()
            ->filter(fn (User $u) => (json_decode((string) $u->pivot?->getAttribute('notifications'), true)[$notification] ?? true) !== false)
            ->values();
    }
}
