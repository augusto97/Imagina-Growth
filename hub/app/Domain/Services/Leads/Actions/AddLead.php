<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * «Agregar al embudo»: el equipo agrega a mano a una persona que ya está en los contactos, desde el panel o desde Claude y ChatGPT
 * (0.90.0). Si ya tenía un lead abierto se actualiza ese, en su embudo, y se dice (0.78.0). El plan debe incluir los leads: si no, null.
 *
 * Quien llama ya comprobó que `$who` puede ver a la persona (`ContactAccess`).
 */
final class AddLead
{
    public function __construct(private readonly LeadIntake $intake) {}

    /** @return array{lead: Lead, already_open: bool}|null */
    public function handle(Workspace $workspace, LeadViewer $who, Contact $contact, ?string $service = null, ?string $value = null, ?LeadPipeline $pipeline = null, ?string $stage = null): ?array
    {
        // La entrada actualiza el lead abierto de la persona (o reabre uno perdido hace poco): si es de otra persona del
        // equipo, se rechaza antes de tocarlo y sin mostrar su ficha (0.42.0).
        $existing = $who->seesAll ? null : Lead::query()->where('contact_id', $contact->id)
            ->where(fn ($q) => $q->where(fn ($o) => $o->whereNull('won_at')->whereNull('lost_at'))
                ->orWhere('lost_at', '>=', now()->subDays(LeadDefaults::REOPEN_LOST_DAYS)))
            ->orderByDesc('created_at')->first();
        if ($existing !== null && $existing->owner_id !== null && ! $who->sees($existing)) {
            throw self::someoneElses();
        }
        $already = Lead::query()->where('contact_id', $contact->id)->whereNull('won_at')->whereNull('lost_at')->exists();
        $id = $this->intake->capture(new LeadIntakeInput(
            workspaceId: $workspace->id, contactId: $contact->id, origin: 'manual', originRef: null,
            service: $service, value: $value, source: ['channel' => 'manual'],
            pipelineId: $pipeline?->id, stage: $stage,
        ));
        if ($id === null) {
            return null;
        }
        $lead = Lead::query()->findOrFail($id);
        // Quien no ve todos los contactos queda a cargo del lead que agregó (o del que no tenía a nadie): si no, no
        // podría abrirlo.
        if (! $who->seesAll && $who->userId !== null && $lead->owner_id !== $who->userId && ($existing === null || $lead->owner_id === null)) {
            $name = User::query()->whereKey($who->userId)->value('name');
            LeadActivity::log($lead, 'owner', $who->actor(), ['from' => $lead->owner_id !== null ? 'usr_'.$lead->owner_id : null, 'to' => 'usr_'.$who->userId, 'to_name' => $name]);
            $lead->forceFill(['owner_id' => $who->userId])->save();
        }
        if (! $who->sees($lead)) {
            throw self::someoneElses();
        }

        return ['lead' => $lead, 'already_open' => $already];
    }

    private static function someoneElses(): ValidationException
    {
        return ValidationException::withMessages(['contact_id' => __('Esta persona ya está en el embudo a cargo de otra persona del equipo.')]);
    }
}
