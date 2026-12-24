<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Panel;

use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Queries\CaseDetail;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los casos en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4 y §2.5): la lista con sus cifras y un caso completo. Cada quien ve los suyos
 * (`CaseAccess`); uno que no puede ver no existe para él (404).
 */
final class CaseController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly CaseList $cases) {}

    /** GET cases {state?, days?, q?, page?} */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $filters = self::filters($request);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000']])['page'] ?? 1);

        return response()->json($this->cases->page($this->current->get(), $filters, $page, InboxAccess::userId($request), InboxAccess::seesAll()));
    }

    /** GET cases/{case} */
    public function show(Request $request, string $case, CaseDetail $detail): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        [$me, $all] = [InboxAccess::userId($request), InboxAccess::seesAll()];
        $found = $this->cases->find($case, $me, $all) ?? abort(404);

        return response()->json(['data' => $detail->for($this->current->get(), $found, $me, $all)]);
    }

    /** GET cases/{case}/files/{file} {view?}: se baja; con `view`, una foto se ve en la página */
    public function file(Request $request, string $case, string $file): Response
    {
        Gate::authorize('ws.useInbox');
        $found = $this->cases->find($case, InboxAccess::userId($request), InboxAccess::seesAll()) ?? abort(404);
        $row = SupportCaseFile::query()->where('case_id', $found->id)->find(PrefixedId::decode(SupportCaseFile::ID_PREFIX, $file) ?? '-') ?? abort(404);

        return CaseFiles::response($row, $request->boolean('view'));
    }

    /** @return array{state: string, days: int, q: string} */
    public static function filters(Request $request): array
    {
        $data = $request->validate([
            'state' => ['sometimes', Rule::in(CaseList::STATES)],
            'days' => ['sometimes', 'integer', Rule::in(CaseList::PERIODS)],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        return ['state' => (string) ($data['state'] ?? 'open'), 'days' => (int) ($data['days'] ?? 30), 'q' => trim((string) ($data['q'] ?? ''))];
    }
}
