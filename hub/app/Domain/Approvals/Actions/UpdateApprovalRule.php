<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Actions;

use App\Domain\Approvals\Support\ApprovalPeople;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prende o apaga «Toda campaña necesita aprobación» y dice de quién (0.94.0, `ApprovalRule`). Al prenderla vale para lo que se programe desde
 * ese momento; lo que ya estaba programado o esperando a Meta sigue como está. Queda en el registro de actividad.
 */
final class UpdateApprovalRule
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>  $users  `users.id` del equipo que pueden aprobar, además de los dueños
     * @param  Approver|null  $guest  alguien sin cuenta
     */
    public function handle(Workspace $workspace, bool $required, array $users, ?Approver $guest, string $byUserId): void
    {
        $team = ApprovalPeople::team($workspace);
        $users = array_values(array_intersect(array_unique($users), array_column($team, 'id')));
        if ($required && $guest === null && $users === [] && ApprovalPeople::owners($team) === []) {
            throw ValidationException::withMessages(['people' => __('Di quién aprueba: alguien del equipo, o el nombre y el WhatsApp o el correo de una persona sin cuenta.')]);
        }
        DB::transaction(function () use ($workspace, $required, $users, $guest, $byUserId): void {
            $row = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $settings = (array) $row->settings;
            $was = (array) ($settings[ApprovalRule::KEY] ?? []);
            $wasRequired = ($was['required'] ?? false) === true;
            $settings[ApprovalRule::KEY] = [
                'required' => $required,
                'users' => $users,
                'guest' => $guest === null ? null : Crypt::encryptString(json_encode(['name' => $guest->name, 'channel' => $guest->channel, 'contact' => $guest->contact], JSON_THROW_ON_ERROR)),
                'since' => $required ? ($wasRequired ? ($was['since'] ?? now()->toIso8601String()) : now()->toIso8601String()) : null,
                'changed_at' => now()->toIso8601String(),
                'changed_by' => $byUserId,
            ];
            $row->forceFill(['settings' => $settings])->save();
            $this->audit->handle($required ? 'workspace.campaign_approval_on' : 'workspace.campaign_approval_off', $row, ['before' => ['required' => $wasRequired], 'after' => ['required' => $required, 'approvers' => count($users) + ($guest === null ? 0 : 1)]], $row->id, userId: $byUserId);
        });
        $workspace->refresh();
    }
}
