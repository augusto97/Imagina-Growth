<?php

declare(strict_types=1);

namespace App\Domain\Agency\Reports;

use App\Domain\Agency\Jobs\SendMonthlyReportJob;
use App\Domain\Agency\Models\MonthlyReport;
use App\Domain\Agency\Models\MonthlyReportReview;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Revisar antes de enviar» del reporte mensual en el panel de agencia (0.29.0, A5): la vista previa del PDF, la nota
 * de la agencia de cada cliente y mes (cifrada; se cambia hasta que el reporte sale; la auditoría guarda solo el largo,
 * nunca el texto) y «Enviar a todos» (un trabajo por cliente, idempotente por cliente y mes: no reenvía lo enviado ni
 * vuelve a encolar lo que ya está en cola). Quién puede: las personas de la agencia (`AgencyAccess`, en el controlador).
 */
final class MonthlyReportReviews
{
    /** Pasado este tiempo, un envío que sigue «en cola» se puede volver a encolar (el trabajo se perdió). */
    public const QUEUED_MINUTES = 30;

    public function __construct(
        private readonly MonthlyReportFacts $facts,
        private readonly MonthlyReportPdf $pdf,
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
    ) {}

    public static function report(Workspace $workspace, CarbonImmutable $period): ?MonthlyReport
    {
        return MonthlyReport::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereDate('period', $period->toDateString())->first();
    }

    public static function review(Workspace $workspace, CarbonImmutable $period): ?MonthlyReportReview
    {
        return MonthlyReportReview::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereDate('period', $period->toDateString())->first();
    }

    /**
     * En qué va el reporte del cliente ese mes: `sent`, `queued`, `failed`, `draft` (se armó antes de terminar el mes),
     * `ready` (generado, sin enviar) o `pending`.
     *
     * @return array{status: string, error: string|null, note: string|null, note_at: string|null, editable: bool}
     */
    public static function state(Workspace $workspace, ?MonthlyReport $report, ?MonthlyReportReview $review): array
    {
        $sent = MonthlyReports::delivered($report, $workspace);
        $status = match (true) {
            $sent => 'sent',
            $review?->send_status === 'queued' => 'queued',
            $review?->send_status === 'failed' => 'failed',
            $report !== null && MonthlyReports::dataUntil($report, $workspace) !== null => 'draft',
            $report !== null => 'ready',
            default => 'pending',
        };

        return [
            'status' => $status,
            'error' => $status === 'failed' ? ($review->send_error ?? 'error') : null,
            'note' => $review?->note,
            'note_at' => $review?->note_at?->toIso8601String(),
            'editable' => ! $sent,
        ];
    }

    /**
     * Guarda (o borra, con un texto vacío) la nota de la agencia. Null si el reporte ya salió: ya no se cambia.
     * Si el reporte ya está generado, su PDF se vuelve a armar con la nota.
     */
    public function saveNote(Workspace $workspace, CarbonImmutable $period, ?string $note, string $userId): ?MonthlyReportReview
    {
        $report = self::report($workspace, $period);
        if (MonthlyReports::delivered($report, $workspace)) {
            return null;
        }
        $note = trim((string) $note);
        $review = $this->current->run($workspace, function () use ($workspace, $period, $note, $userId): MonthlyReportReview {
            $review = MonthlyReportReview::query()->firstOrNew(['workspace_id' => $workspace->id, 'period' => $period->toDateString()]);
            $review->fill(['note' => $note === '' ? null : $note, 'note_by' => $userId, 'note_at' => now()])->save();

            return $review;
        });
        if ($report !== null) {
            $this->current->run($workspace, fn () => $report->forceFill(['pdf_path' => $this->pdf->render($workspace, $report)])->save());
        }
        $this->audit->handle('agency.report_note_saved', $review, ['period' => $period->format('Y-m'), 'chars' => mb_strlen($note)], $workspace->id, null, $userId);

        return $review;
    }

    /**
     * El PDF sin guardar nada: el del reporte generado o, si todavía no existe o se armó antes de terminar el mes, uno
     * con los hechos de hoy y el resumen sin IA (no gasta la IA). Siempre con la nota de la agencia vigente.
     */
    public function preview(Workspace $workspace, CarbonImmutable $period): string
    {
        return $this->current->run($workspace, function () use ($workspace, $period): string {
            $report = self::report($workspace, $period);
            if ($report === null || MonthlyReports::dataUntil($report, $workspace) !== null) {
                $facts = $this->facts->build($workspace, $period);
                $report = new MonthlyReport(['workspace_id' => $workspace->id, 'period' => $period->toDateString(), 'facts' => $facts,
                    'summary' => MonthlyReportSummary::template($facts), 'summary_source' => 'fallback']);
            }

            return $this->pdf->bytes($workspace, $report);
        });
    }

    /**
     * Encola el envío del reporte de un cliente: `queued`, `already_sent`, `already_queued` o `draft` (el mes no ha
     * terminado: no sale en lote).
     */
    public function queue(Workspace $workspace, CarbonImmutable $period, string $userId): string
    {
        if (MonthlyReports::inProgress($workspace, $period->format('Y-m'))) {
            return 'draft';
        }
        if (MonthlyReports::delivered(self::report($workspace, $period), $workspace)) {
            return 'already_sent';
        }
        $result = DB::transaction(function () use ($workspace, $period, $userId): string {
            $review = MonthlyReportReview::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
                ->whereDate('period', $period->toDateString())->lockForUpdate()->first()
                ?? new MonthlyReportReview(['workspace_id' => $workspace->id, 'period' => $period->toDateString()]);
            if ($review->send_status === 'queued' && $review->send_queued_at?->gt(now()->subMinutes(self::QUEUED_MINUTES))) {
                return 'already_queued';
            }
            $review->forceFill(['send_status' => 'queued', 'send_queued_at' => now(), 'send_queued_by' => $userId, 'send_error' => null])->save();

            return 'queued';
        });
        if ($result === 'queued') {
            SendMonthlyReportJob::dispatch($workspace->id, $period->format('Y-m'))->afterCommit();
            $this->audit->handle('agency.report_queued', null, ['period' => $period->format('Y-m')], $workspace->id, null, $userId);
        }

        return $result;
    }

    /** Deja en la revisión cómo terminó el envío (lo llama el trabajo). */
    public static function finished(string $workspaceId, string $month, string $status): void
    {
        $failed = $status === 'no_recipients' || $status === 'error';
        MonthlyReportReview::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereDate('period', $month.'-01')
            ->update(['send_status' => $failed ? 'failed' : null, 'send_error' => $failed ? $status : null, 'updated_at' => now()]);
    }
}
