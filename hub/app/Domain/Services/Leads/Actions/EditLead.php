<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Services\Leads\Support\NextStep;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Lo que una persona cambia en un lead sin moverlo de etapa: a quién le toca, cuánto vale, el servicio y el próximo paso. Lo usan el panel
 * y el conector (0.90.0): el responsable solo lo cambia quien ve todos los contactos y el valor de uno ganado no baja de lo que ya pagó.
 */
final class EditLead
{
    public function __construct(private readonly SetLostReason $reason) {}

    /**
     * @param  array<string, mixed>  $changes  solo lo que cambia: `owner_id` (`usr_…` o null), `value`, `service`, `next_step`, `next_step_at` y, en uno
     *                                         que ya se perdió, `lost_reason`
     */
    public function handle(Workspace $workspace, LeadViewer $who, Lead $lead, array $changes): Lead
    {
        if (array_key_exists('owner_id', $changes)) {
            if (! $who->seesAll) {
                throw new HttpException(403, (string) __('Solo un dueño, administrador o mercadeo puede reasignar leads.'));
            }
            $this->owner($lead, $changes['owner_id'] !== null ? LeadTeam::find($workspace, (string) $changes['owner_id']) : null, $who);
        }
        if (array_key_exists('value', $changes)) {
            $value = $changes['value'] !== null ? number_format((float) $changes['value'], 2, '.', '') : null;
            $paid = LeadMoney::paidOver($lead, $value);
            if ($paid !== null) {
                throw ValidationException::withMessages(['value' => __('Ya pagó :amount: el valor no puede ser menor.', ['amount' => OrderActions::money($paid, $workspace->currency)])]);
            }
            if ($value !== $lead->value_ws) {
                LeadActivity::log($lead, 'value', $who->actor(), ['value' => $value]);
                $lead->value_ws = $value;
            }
        }
        foreach (['service', 'next_step'] as $field) {
            if (array_key_exists($field, $changes)) {
                $lead->{$field} = $changes[$field] !== null && trim((string) $changes[$field]) !== '' ? trim((string) $changes[$field]) : null;
            }
        }
        if (array_key_exists('next_step_at', $changes)) {
            $lead->next_step_at = $changes['next_step_at'] !== null ? NextStep::at($workspace, (string) $changes['next_step_at']) : null;
        }
        $lead->save();
        if (array_key_exists('lost_reason', $changes) && $lead->lost_at !== null) {
            // Si lo que dice es uno de los motivos del negocio, queda ese; si no, es el detalle del que ya tenía (0.92.0).
            $list = LostReasons::for($workspace->id);
            $text = is_string($changes['lost_reason']) && trim($changes['lost_reason']) !== '' ? $changes['lost_reason'] : null;
            $this->reason->handle($list, $lead, $text === null ? null : ($list->read(null, $text)[0] ?? $lead->lost_reason_key), $text, $who->actor());
        }

        return $lead;
    }

    private function owner(Lead $lead, ?User $owner, LeadViewer $who): void
    {
        if ($owner?->id === $lead->owner_id) {
            return;
        }
        LeadActivity::log($lead, 'owner', $who->actor(), ['from' => $lead->owner_id !== null ? 'usr_'.$lead->owner_id : null, 'to' => $owner?->publicId(), 'to_name' => $owner?->name]);
        $lead->owner_id = $owner?->id;
    }
}
