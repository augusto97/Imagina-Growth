<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Actions;

use App\Domain\Contacts\Actions\ChangeContactAddress;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;

final class CreateDataRequest
{
    /** Días hábiles de plazo por país (cumplimiento.md §9: 15 en Colombia para consultas) [validar por tipo y país]. */
    private const DUE_DAYS = ['CO' => 15, 'MX' => 20, 'VE' => 15];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param array<string, mixed> $evidence */
    public function handle(Workspace $workspace, ?string $contactId, string $kind, ?string $requester, string $origin, ?string $userId = null, array $evidence = []): DataRequest
    {
        $request = DataRequest::query()->create([
            'workspace_id' => $workspace->id,
            'contact_id' => $contactId,
            'kind' => $kind,
            'requester' => $requester,
            'status' => 'pending',
            'due_at' => BusinessDays::add(now(), self::DUE_DAYS[$workspace->country] ?? 15, $workspace->country),
            'evidence' => ['origin' => $origin] + $evidence,
            'created_by' => $userId,
        ]);
        $this->audit->handle('data_request.created', $request, ['kind' => $kind, 'origin' => $origin], $workspace->id, null, $userId);
        if ($userId === null) {
            self::notify($workspace, $request, 'received'); // la que registra el equipo no hace falta avisarla
        }

        return $request;
    }

    /** La persona de quien es ese correo o teléfono (ya normalizado), si está en el negocio. */
    public static function contactFor(Workspace $workspace, ?string $requester): ?string
    {
        if ($requester === null || $requester === '') {
            return null;
        }

        return ChangeContactAddress::holder($workspace->id, str_contains($requester, '@') ? ChangeContactAddress::EMAIL : ChangeContactAddress::PHONE, $requester)?->id;
    }

    /**
     * Avisa a los dueños y administradores: al llegar y cuando el plazo legal está por vencer (0.78.0). Sin el correo ni el
     * teléfono de quien pide.
     *
     * @param  'received'|'due'  $moment
     */
    public static function notify(Workspace $workspace, DataRequest $request, string $moment): void
    {
        $date = $request->due_at?->copy()->setTimezone((string) $workspace->timezone)->locale('es')->isoFormat('D [de] MMMM');
        $what = $request->kind === 'delete' ? __('Alguien pidió que borres sus datos.') : __('Alguien pidió una copia de sus datos.');
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'data_request.'.$moment, group: 'connections',
            title: $moment === 'due' ? __('Una solicitud de datos personales está por vencer') : __('Llegó una solicitud de datos personales'),
            body: $date !== null ? __(':what Tienes hasta el :date para responder.', ['what' => $what, 'date' => $date]) : $what,
            path: 'consentimiento?seccion=solicitudes', dedupe: 'data_request.'.$moment.':'.$request->id,
            subjectType: 'data_request', subjectId: $request->id,
        ));
    }
}
