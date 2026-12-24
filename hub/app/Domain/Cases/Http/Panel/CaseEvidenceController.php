<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Panel;

use App\Domain\Cases\Queries\CaseDetail;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Support\CasePdf;
use App\Domain\Cases\Support\CaseSheet;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * La evidencia (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): un caso en PDF, para quien lo puede ver, y el registro de todos en una hoja, para
 * quien puede descargar datos de clientes. Las dos quedan en el registro de actividad.
 */
final class CaseEvidenceController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET cases/{case}/pdf {notes?}: con `notes`, también las notas y los nombres del equipo */
    public function pdf(Request $request, string $case, CaseList $cases, CaseDetail $detail): Response
    {
        Gate::authorize('ws.useInbox');
        $notes = (bool) ($request->validate(['notes' => ['sometimes', 'boolean']])['notes'] ?? false);
        [$ws, $me, $all] = [$this->current->get(), InboxAccess::userId($request), InboxAccess::seesAll()];
        $found = $cases->find($case, $me, $all) ?? abort(404);
        $bytes = CasePdf::bytes($ws, $detail->for($ws, $found, $me, $all), $notes);
        $this->audit->handle('support_case.pdf_exported', $found, ['number' => $found->number, 'notes' => $notes], $ws->id, null, $me);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="caso-'.$found->number.($notes ? '-completo' : '').'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    /** GET cases/export {days?}: todos los que entraron en esos días, también los anulados */
    public function sheet(Request $request): BinaryFileResponse
    {
        Gate::authorize('ws.useInbox');
        Gate::authorize('ws.exportContacts');
        $days = (int) ($request->validate(['days' => ['sometimes', 'integer', Rule::in(CaseList::PERIODS)]])['days'] ?? 30);
        $ws = $this->current->get();
        $path = (string) tempnam(sys_get_temp_dir(), 'casos');
        $count = WorkspaceLocale::run($ws, fn (): int => CaseSheet::write($ws, $days, $path));
        $this->audit->handle('support_case.list_exported', null, ['count' => $count, 'days' => $days], $ws->id, null, InboxAccess::userId($request));

        return response()->download($path, 'casos-'.now()->setTimezone($ws->timezone)->format('Y-m-d').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }
}
