<?php

declare(strict_types=1);

namespace App\Domain\Agency\Http;

use App\Domain\Agency\Http\Concerns\ResolvesAgency;
use App\Domain\Agency\Models\MonthlyReport;
use App\Domain\Agency\Models\MonthlyReportReview;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Agency\Reports\MonthlyReportReviews;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reportes mensuales con marca (M22). Dos vistas:
 * - la del cliente: `reports…` del espacio de trabajo actual (ver y descargar con
 *   `viewDashboards`; generar y reenviar con `manageWorkspace` o siendo de la agencia);
 * - la de la agencia: `agency/reports…`, todos sus clientes de un mes, con «Revisar antes de enviar» (vista previa del
 *   PDF, nota de la agencia y «Enviar a todos», `MonthlyReportReviews`, 0.29.0).
 */
final class MonthlyReportController
{
    use ResolvesAgency;

    public function __construct(private readonly CurrentWorkspace $current, private readonly MonthlyReports $reports) {}

    /** GET reports */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $ws = $this->current->get();
        $list = MonthlyReport::query()->orderByDesc('period')->limit(36)->get();

        return response()->json([
            'reports' => $list->map(fn (MonthlyReport $r) => self::present($r, $ws))->values(),
            'can_manage' => $this->canManage($request->user(), $ws),
            'last_month' => MonthlyReports::lastMonth($ws)->format('Y-m'),
            // A quién le llegan los informes (los dueños que no los apagaron en sus avisos), enmascarados.
            'recipients' => [
                'monthly' => self::maskedRecipients(MonthlyReports::recipients($ws)),
                'weekly' => self::maskedRecipients(MonthlyReports::recipients($ws, 'weekly_report')),
            ],
        ]);
    }

    /**
     * GET reports/preview?month=AAAA-MM — los hechos del informe de un mes (por defecto el anterior) sin guardarlo ni
     * escribir el resumen: la vista previa de lo que va a llegar.
     */
    public function preview(Request $request, MonthlyReportFacts $facts): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $ws = $this->current->get();
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;
        $period = $month !== null ? $this->month($ws, $month) : MonthlyReports::lastMonth($ws);

        return response()->json(['period' => $period->format('Y-m'), 'facts' => $facts->build($ws, $period)]);
    }

    /**
     * @param  Collection<int, User>  $users
     * @return array{count: int, masked: list<string>}
     */
    private static function maskedRecipients(Collection $users): array
    {
        return ['count' => $users->count(), 'masked' => array_values($users->map(fn (User $u) => Pii::maskEmail((string) $u->email))->all())];
    }

    /** GET reports/{report} */
    public function show(string $report): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = MonthlyReport::findByPublicId($report) ?? abort(404);

        return response()->json(['report' => self::present($model, $this->current->get(), true)]);
    }

    /** GET reports/{report}/pdf */
    public function pdf(string $report): StreamedResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = MonthlyReport::findByPublicId($report) ?? abort(404);

        return $this->download($model);
    }

    /** POST reports/generate {month: AAAA-MM, send?: bool, draft?: bool} — `draft` confirma mandar un mes sin terminar. */
    public function generate(Request $request): JsonResponse
    {
        $ws = $this->current->get();
        abort_unless($this->canManage($request->user(), $ws), 403);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'send' => ['sometimes', 'boolean'], 'draft' => ['sometimes', 'boolean']]);
        $period = $this->month($ws, $data['month']);
        $draft = ($data['send'] ?? false) && $this->confirmedDraft($request, $ws, $data['month']);
        $report = $this->reports->generate($ws, $period, force: true);
        $sent = ($data['send'] ?? false) ? $this->reports->send($ws, $report, force: true, userId: $this->userId($request), confirmedDraft: $draft) : null;

        return response()->json(['report' => self::present($report->refresh(), $ws, true), 'sent' => $sent], 201);
    }

    /** POST reports/{report}/send {draft?: bool} — reenvía a los dueños. */
    public function send(Request $request, string $report): JsonResponse
    {
        $ws = $this->current->get();
        abort_unless($this->canManage($request->user(), $ws), 403);
        $model = MonthlyReport::findByPublicId($report) ?? abort(404);
        $draft = $this->confirmedDraft($request, $ws, $model->period->format('Y-m'));
        $result = $this->reports->send($ws, $model, force: true, userId: $this->userId($request), confirmedDraft: $draft);

        return response()->json(['report' => self::present($model->refresh(), $ws), 'sent' => $result]);
    }

    /** GET agency/reports?month=AAAA-MM — el reporte de cada cliente en ese mes. */
    public function agencyIndex(Request $request): JsonResponse
    {
        $user = $this->agencyUser($request);
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;
        $clients = Workspace::query()->whereIn('account_id', $this->agencyAccountIds($user))->orderBy('name')->get();
        $rows = [];
        foreach ($clients as $ws) {
            $rows[] = $this->agencyRow($ws, $month !== null ? $this->month($ws, $month) : MonthlyReports::lastMonth($ws));
        }

        return response()->json(['month' => $month ?? CarbonImmutable::now()->subMonthNoOverflow()->format('Y-m'), 'clients' => $rows]);
    }

    /**
     * GET agency/reports/{client}/preview?month=AAAA-MM — «Revisar antes de enviar» (0.29.0): el PDF tal como va a salir,
     * con la nota de la agencia, sin guardarlo ni gastar la IA.
     */
    public function agencyPreview(Request $request, string $client, MonthlyReportReviews $reviews): Response
    {
        $user = $this->agencyUser($request);
        $ws = $this->clientWorkspace($user, $client);
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;
        $period = $month !== null ? $this->month($ws, $month) : MonthlyReports::lastMonth($ws);

        return response($reviews->preview($ws, $period), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="vista-previa-'.$period->format('Y-m').'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** PUT agency/reports/{client}/note {month, note} — la nota de la agencia de ese mes; 409 si el reporte ya salió. */
    public function agencyNote(Request $request, string $client, MonthlyReportReviews $reviews): JsonResponse
    {
        $user = $this->agencyUser($request);
        $ws = $this->clientWorkspace($user, $client);
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'note' => ['nullable', 'string', 'max:'.MonthlyReportReview::NOTE_MAX],
        ]);
        $period = $this->month($ws, $data['month']);
        if ($reviews->saveNote($ws, $period, $data['note'] ?? null, $user->id) === null) {
            return response()->json(['message' => __('Ese reporte ya se envió: la nota ya no se puede cambiar.')], 409);
        }

        return response()->json(['client' => $this->agencyRow($ws, $period)]);
    }

    /**
     * POST agency/reports/send-all {month} — «Enviar a todos» (0.29.0): encola el reporte de cada cliente (uno por
     * cliente y mes: no reenvía lo enviado ni repite lo que está en cola) y devuelve en qué va cada uno. Un mes sin
     * terminar no sale en lote (`counts.draft`, 0.76.0).
     */
    public function agencySendAll(Request $request, MonthlyReportReviews $reviews): JsonResponse
    {
        $user = $this->agencyUser($request);
        $month = (string) $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $clients = Workspace::query()->whereIn('account_id', $this->agencyAccountIds($user))->orderBy('name')->get();
        $counts = ['queued' => 0, 'already_sent' => 0, 'already_queued' => 0, 'draft' => 0];
        $rows = [];
        foreach ($clients as $ws) {
            $period = $this->month($ws, $month);
            $counts[$reviews->queue($ws, $period, $user->id)]++;
            $rows[] = $this->agencyRow($ws, $period);
        }

        return response()->json(['month' => $month, 'counts' => $counts, 'clients' => $rows]);
    }

    /** @return array<string, mixed> */
    private function agencyRow(Workspace $ws, CarbonImmutable $period): array
    {
        $report = MonthlyReportReviews::report($ws, $period);

        return [
            'workspace_id' => $ws->publicId(),
            'workspace' => $ws->name,
            'period' => $period->format('Y-m'),
            'owners' => MonthlyReports::recipients($ws)->count(),
            'in_progress' => MonthlyReports::inProgress($ws, $period->format('Y-m')),
            'report' => $report !== null ? self::present($report, $ws) : null,
            'review' => MonthlyReportReviews::state($ws, $report, MonthlyReportReviews::review($ws, $period)),
        ];
    }

    /** POST agency/reports/{client}/generate {month, send?, draft?} */
    public function agencyGenerate(Request $request, string $client): JsonResponse
    {
        $user = $this->agencyUser($request);
        $ws = $this->clientWorkspace($user, $client);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'send' => ['sometimes', 'boolean'], 'draft' => ['sometimes', 'boolean']]);
        $period = $this->month($ws, $data['month']);
        $draft = ($data['send'] ?? false) && $this->confirmedDraft($request, $ws, $data['month']);
        $report = $this->reports->generate($ws, $period, force: true);
        $sent = ($data['send'] ?? false) ? $this->reports->send($ws, $report, force: true, userId: $user->id, confirmedDraft: $draft) : null;

        return response()->json(['report' => self::present($report->refresh(), $ws, true), 'sent' => $sent], 201);
    }

    /** POST agency/reports/{client}/{report}/send {draft?: bool} */
    public function agencySend(Request $request, string $client, string $report): JsonResponse
    {
        $user = $this->agencyUser($request);
        $ws = $this->clientWorkspace($user, $client);
        $model = $this->agencyReport($ws, $report);

        $draft = $this->confirmedDraft($request, $ws, $model->period->format('Y-m'));
        $result = $this->reports->send($ws, $model, force: true, userId: $user->id, confirmedDraft: $draft);

        return response()->json(['report' => self::present($model->refresh(), $ws), 'sent' => $result]);
    }

    /** GET agency/reports/{client}/{report}/pdf */
    public function agencyPdf(Request $request, string $client, string $report): StreamedResponse
    {
        $user = $this->agencyUser($request);

        return $this->download($this->agencyReport($this->clientWorkspace($user, $client), $report));
    }

    private function agencyReport(Workspace $ws, string $publicId): MonthlyReport
    {
        $id = PrefixedId::decode(MonthlyReport::ID_PREFIX, $publicId);

        return ($id === null ? null : MonthlyReport::withoutWorkspaceScope()->where('workspace_id', $ws->id)->find($id)) ?? abort(404);
    }

    private function download(MonthlyReport $report): StreamedResponse
    {
        if (! is_string($report->pdf_path) || ! Storage::disk('local')->exists($report->pdf_path)) {
            abort(404);
        }

        return Storage::disk('local')->download($report->pdf_path, 'reporte-'.$report->period->format('Y-m').'.pdf', ['Content-Type' => 'application/pdf']);
    }

    private function canManage(mixed $user, Workspace $ws): bool
    {
        return Gate::allows('ws.manageWorkspace') || ($user instanceof User && AgencyAccess::canView($user, $ws));
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user instanceof User ? $user->id : null;
    }

    private function month(Workspace $ws, string $month): CarbonImmutable
    {
        $start = MonthlyReports::start($ws, $month);
        abort_if($start->isFuture(), 422, __('Ese mes todavía no empieza. Elige este mes o uno anterior.'));

        return $start;
    }

    /**
     * Mandar un mes sin terminar exige decirlo (`draft: true`, 0.76.0): así nadie le manda a un cliente un reporte a
     * medias sin darse cuenta. Devuelve si es un borrador confirmado; sin confirmar, 422.
     */
    private function confirmedDraft(Request $request, Workspace $ws, string $month): bool
    {
        if (! MonthlyReports::inProgress($ws, $month)) {
            return false;
        }
        abort_unless($request->boolean('draft'), 422, __('El mes todavía no termina: el reporte es un borrador con los datos de hasta hoy. Confirma si quieres enviarlo así.'));

        return true;
    }

    /** @return array<string, mixed> */
    public static function present(MonthlyReport $r, Workspace $ws, bool $detail = false): array
    {
        $facts = (array) $r->facts;
        $data = [
            'id' => $r->publicId(),
            'period' => $r->period->format('Y-m'),
            'month' => (string) ($facts['mes'] ?? ''),
            'currency' => (string) ($facts['moneda'] ?? $ws->currency),
            'generated' => (float) ($facts['dinero_generado']['total'] ?? 0),
            'change_pct' => $facts['dinero_generado']['cambio_vs_anterior_pct'] ?? null,
            'summary_source' => $r->summary_source,
            'has_pdf' => is_string($r->pdf_path),
            // Borrador (0.76.0): hasta qué día tiene datos si se armó antes de terminar el mes, y si el mes sigue corriendo.
            'data_until' => MonthlyReports::dataUntil($r, $ws),
            'in_progress' => MonthlyReports::inProgress($ws, $r->period->format('Y-m')),
            'sent_at' => $r->sent_at?->toIso8601String(),
            'recipients' => ['count' => (int) ($r->recipients['count'] ?? 0), 'masked' => array_values((array) ($r->recipients['masked'] ?? []))],
            'created_at' => $r->created_at?->toIso8601String(),
        ];
        if ($detail) {
            $data['summary'] = $r->summary;
            $data['facts'] = array_diff_key($facts, ['validacion' => true]);
        }

        return $data;
    }
}
