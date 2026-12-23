<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\AuditLogQuery;
use App\Domain\Workspaces\Support\AuditActions;
use App\Domain\Workspaces\Support\AuditEntryPresenter;
use App\Support\Csv;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Registro de actividad (0.31.0, A8): quién hizo qué, en palabras, con antes → después, filtros por persona, tipo y
 * fechas, cursor y la descarga en CSV (dueño o administrador, queda en el registro, sin datos personales en claro:
 * los valores llegan enmascarados de `RecordAuditLog` y no salen IDs, IP ni correos).
 */
final class AuditLogController
{
    public const PER_PAGE = 50;

    /** Tope de filas de una descarga: para más, se filtra por fechas. */
    public const EXPORT_MAX = 10000;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET /api/w/{workspace}/audit-logs?user=&type=&from=&to=&cursor= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewAuditLog');
        $filters = $this->filters($request);
        $cursor = $request->validate(['cursor' => ['nullable', 'integer', 'min:1']])['cursor'] ?? null;
        $workspace = $this->current->get();
        [$logs, $next] = AuditLogQuery::page($workspace, $filters, $cursor !== null ? (int) $cursor : null, self::PER_PAGE);

        return response()->json([
            'data' => AuditEntryPresenter::rows($logs, $workspace->id),
            'next_cursor' => $next,
            'meta' => [
                'people' => AuditLogQuery::people($workspace),
                'machines' => array_map(fn (string $k) => ['id' => $k, 'name' => __('audit.actors.'.$k)], AuditLogQuery::MACHINES),
                'types' => AuditActions::groups(),
                'can_export' => Gate::allows('ws.manageWorkspace'),
                'export_max' => self::EXPORT_MAX,
            ],
        ]);
    }

    /** GET /api/w/{workspace}/audit-logs/export?user=&type=&from=&to= — CSV, el más nuevo primero. */
    public function export(Request $request, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.viewAuditLog');
        Gate::authorize('ws.manageWorkspace');
        $filters = $this->filters($request);
        $workspace = $this->current->get();
        $total = AuditLogQuery::filtered($workspace, $filters)->count();
        $audit->handle('audit.exported', null, [
            'count' => min($total, self::EXPORT_MAX),
            'filters' => array_keys(array_filter($filters, fn ($v) => $v !== null && $v !== '')),
        ], $workspace->id);
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $filename = 'registro-de-actividad-'.now($tz)->format('Ymd').'.csv';

        // El archivo se escribe después de que la petición terminó: el espacio de trabajo y su idioma van explícitos.
        return response()->streamDownload(fn () => $this->current->run($workspace, fn () => WorkspaceLocale::run(
            $workspace,
            fn () => $this->writeCsv($workspace, $filters, $tz),
        )), $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param array{user: string|null, type: string|null, from: string|null, to: string|null} $filters */
    private function writeCsv(Workspace $workspace, array $filters, string $tz): void
    {
        $out = fopen('php://output', 'wb');
        if ($out === false) {
            return;
        }
        fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel abre bien las tildes
        fputcsv($out, [__('audit.csv.when'), __('audit.csv.who'), __('audit.csv.type'), __('audit.csv.action'), __('audit.csv.changes'), __('audit.csv.details')], ',', '"', '');
        $sent = 0;
        $cursor = null;
        while ($sent < self::EXPORT_MAX) {
            [$logs] = AuditLogQuery::page($workspace, $filters, $cursor, min(500, self::EXPORT_MAX - $sent));
            if ($logs->isEmpty()) {
                break;
            }
            foreach (AuditEntryPresenter::rows($logs, $workspace->id) as $row) {
                $when = is_string($row['created_at']) ? CarbonImmutable::parse($row['created_at'])->setTimezone($tz)->format('Y-m-d H:i') : '';
                fputcsv($out, Csv::row([
                    $when, (string) $row['actor']['name'], (string) $row['group_label'], AuditEntryPresenter::labelLine($row),
                    AuditEntryPresenter::changesLine($row), AuditEntryPresenter::detailsLine($row),
                ]), ',', '"', '');
            }
            $sent += $logs->count();
            /** @var AuditLog $last */
            $last = $logs->last();
            $cursor = (int) $last->id;
        }
        fclose($out);
    }

    /**
     * @return array{user: string|null, type: string|null, from: string|null, to: string|null}
     */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'user' => ['nullable', 'string', 'max:40'],
            'type' => ['nullable', 'string', Rule::in(AuditActions::GROUPS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return [
            'user' => $data['user'] ?? null,
            'type' => $data['type'] ?? null,
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
        ];
    }
}
