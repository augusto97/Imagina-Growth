<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents\Http;

use App\Domain\Inbox\Incidents\IncidentView;
use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Inbox\Incidents\ReviewIncidents;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** «Muchos escriben por lo mismo» en la bandeja (0.93.0, docs/diseno/reglas-y-ritmo.md §4). */
final class IncidentController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly IncidentView $view) {}

    /** GET inbox/incidents: los que están pasando, para la franja y «Ahora» */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();

        return response()->json(['enabled' => ReviewIncidents::on($ws), 'data' => $this->view->open($ws, InboxAccess::userId($request), InboxAccess::seesAll())]);
    }

    /** GET inbox/incidents/{inc}: uno, también si ya terminó (el enlace de un aviso) */
    public function show(Request $request, string $incident): JsonResponse
    {
        return $this->present($request, $this->find($incident));
    }

    /** POST inbox/incidents/{inc}/known {known?}: «Ya lo sé», para quien lo toca: se le quita de encima y no se le avisa más de este */
    public function known(Request $request, string $incident): JsonResponse
    {
        $found = $this->find($incident);
        $known = (bool) ($request->validate(['known' => ['sometimes', 'boolean']])['known'] ?? true);
        $userId = InboxAccess::userId($request);
        $found = DB::transaction(function () use ($found, $known, $userId): ChatIncident {
            // Dos personas a la vez: ninguna borra lo que dijo la otra.
            $row = ChatIncident::query()->lockForUpdate()->findOrFail($found->id);
            $others = array_values(array_diff($row->known_by ?? [], [$userId]));
            $row->forceFill(['known_by' => $known ? [...$others, $userId] : $others])->save();

            return $row;
        });

        return $this->present($request, $found);
    }

    /** PUT inbox/incidents {enabled}: avisar o no cuando muchos escriben por lo mismo */
    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $on = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $ws = $this->current->get();
        $settings = (array) ($ws->settings ?? []);
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['incidents' => $on]);
        $ws->forceFill(['settings' => $settings])->save();
        if (! $on) {
            // Se apagó: los que estaban pasando dejan de mostrarse ahora, no en la próxima revisión.
            ChatIncident::query()->open()->update(['ended_at' => now()]);
        }
        $audit->handle('inbox.incidents_saved', $ws, ['enabled' => $on], $ws->id, null, InboxAccess::userId($request));

        return response()->json(['enabled' => $on]);
    }

    private function find(string $publicId): ChatIncident
    {
        Gate::authorize('ws.useInbox');
        $found = ChatIncident::findByPublicId($publicId);
        abort_if($found === null, 404);

        return $found;
    }

    private function present(Request $request, ChatIncident $incident): JsonResponse
    {
        return response()->json(['data' => $this->view->one($this->current->get(), $incident, InboxAccess::userId($request), InboxAccess::seesAll())]);
    }
}
