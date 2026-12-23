<?php

declare(strict_types=1);

namespace App\Domain\ImaginaProposals\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\ImaginaProposals\Models\ProposalConnection;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;

/**
 * Un aviso de Imagina Proposals (0.80.0): busca a la persona por su correo y deja en su lead que vio, firmó o pagó la
 * propuesta. Si el negocio eligió una etapa para eso, pasa el lead: siempre hacia adelante, solo en el embudo principal y
 * nunca uno cerrado. No crea personas ni leads, y no guarda el correo, el asunto ni el enlace de la propuesta (trae su
 * llave). Corre con el espacio de trabajo activo.
 */
final class ApplyProposalEvent
{
    private const STEP_OF = ['proposal.viewed' => 'viewed', 'proposal.accepted' => 'signed', 'proposal.signed' => 'signed', 'proposal.payment.paid' => 'paid'];

    /** Un lead cerrado hace poco también se anota: se ganó al firmar y la propuesta se paga después. */
    private const CLOSED_DAYS = 90;

    public function __construct(private readonly ChangeLeadStage $stage) {}

    /**
     * @param  array<string, mixed>  $data  el `data` del aviso
     * @return 'moved'|'noted'|'no_contact'|'no_lead'|null null si el aviso no es de los que importan
     */
    public function handle(Workspace $workspace, ProposalConnection $connection, string $event, array $data): ?string
    {
        $step = self::STEP_OF[$event] ?? null;
        if ($step === null) {
            return null;
        }
        $email = ((array) ($data['contact'] ?? []))['email'] ?? null;
        $email = is_string($email) ? BlindIndex::normalizeEmail($email) : '';
        $contact = $email !== '' ? Contact::query()->where('email_bidx', BlindIndex::email($workspace->id, $email))->whereNull('merged_into_id')->first() : null;
        if ($contact === null) {
            return 'no_contact';
        }
        $leads = fn () => Lead::query()->where('contact_id', $contact->id)->orderByDesc('created_at')->orderByDesc('id');
        $lead = $leads()->whereNull('won_at')->whereNull('lost_at')->first()
            ?? $leads()->where(fn ($q) => $q->where('won_at', '>=', now()->subDays(self::CLOSED_DAYS))->orWhere('lost_at', '>=', now()->subDays(self::CLOSED_DAYS)))->first();
        if ($lead === null) {
            return 'no_lead';
        }
        $proposal = (array) ($data['proposal'] ?? []);
        $total = is_numeric($proposal['total'] ?? null) && (float) $proposal['total'] > 0 ? number_format((float) $proposal['total'], 2, '.', '') : null;
        $currency = is_string($proposal['currency'] ?? null) ? mb_substr($proposal['currency'], 0, 3) : null;
        $number = is_string($proposal['document_number'] ?? null) ? mb_substr($proposal['document_number'], 0, 40) : '';
        // Aceptar y firmar son el mismo paso: se anota una vez por propuesta.
        $noted = $number !== '' && LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'proposal')->where('data->step', $step)->where('data->number', $number)->exists();
        if (! $noted) {
            LeadActivity::log($lead, 'proposal', 'system', array_filter(['step' => $step, 'number' => $number, 'total' => $total, 'currency' => $currency], fn ($v) => $v !== null && $v !== ''));
            $lead->forceFill(['last_activity_at' => now()])->save();
        }
        $to = $connection->stages[$step] ?? null;
        if ($to === null || ! $this->goesForward($lead, $to)) {
            return 'noted';
        }
        $won = Pipelines::for($lead)->kindOf($to) === 'won';
        // El valor es el total de la propuesta, y solo si está en la moneda del negocio: Growth no convierte.
        $this->stage->handle($workspace, $lead, $to, 'system', value: $won && $currency === $workspace->currency ? $total : null, sameOrder: false); // no es un pedido de la tienda (0.84.0)

        return 'moved';
    }

    private function goesForward(Lead $lead, string $to): bool
    {
        $pipeline = Pipelines::for($lead);
        $keys = array_column($pipeline->stages, 'key');
        $from = array_search($lead->stage, $keys, true);
        $at = array_search($to, $keys, true);

        return $lead->isOpen() && $pipeline->is_default && $at !== false && $from !== false && $pipeline->kindOf($to) !== 'lost'
            && ($at > $from || $pipeline->kindOf($to) === 'won');
    }
}
