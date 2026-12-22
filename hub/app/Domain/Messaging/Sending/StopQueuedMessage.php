<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Sending;

use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Cierra un mensaje que ya estaba en la fila o aplazado y no debe salir (0.75.0): la persona se dio de baja o ya compró, su
 * campaña se canceló, o venció esperando. El motivo queda en el mensaje (`policy_reason`), en su destinatario de la campaña
 * y en el paso de la automatización, que es donde se ve; y el cupo de frecuencia que había apartado vuelve a la persona.
 *
 * El cambio es atómico: si otro proceso ya lo tomó para enviarlo, no se toca. No emite `message.failed`: no fue un fallo
 * de entrega y no debe despertar automatizaciones que reaccionan a un fallo.
 */
final class StopQueuedMessage
{
    public function __construct(private readonly SendPolicy $policy) {}

    public function handle(Workspace $workspace, Message $message, string $reason): bool
    {
        // Lo que se venció es un fallo (hay que mirarlo); lo cancelado se omitió; el resto no se podía enviar.
        $status = match ($reason) {
            PolicyDecision::EXPIRED => 'failed',
            PolicyDecision::CANCELLED, PolicyDecision::TOO_LATE => 'skipped',
            default => 'denied',
        };
        $changes = ['status' => $status, 'policy_reason' => $reason, 'deferred_until' => null, 'failed_reason' => PolicyDecision::label($reason)]
            + ($status === 'failed' ? ['error_code' => $reason] : []);
        if (Message::query()->whereKey($message->id)->whereIn('status', ['queued', 'deferred'])->update($changes + ['updated_at' => now()]) !== 1) {
            return false;
        }
        $message->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
        ChatPulse::delivery($message);

        $payload = $message->payload ?? [];
        $contact = $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null;
        $account = $message->channel_account_id !== null ? ChannelAccount::query()->find($message->channel_account_id) : null;
        $this->policy->release(new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->source_type, $account,
            isTest: (bool) ($payload['test'] ?? false), to: is_string($payload['to'] ?? null) ? $payload['to'] : null), CarbonImmutable::instance($message->queued_at ?? now()));

        if ($message->campaign_id !== null && $message->contact_id !== null) {
            CampaignRecipient::query()->where('campaign_id', $message->campaign_id)->where('contact_id', $message->contact_id)->where('is_holdout', false)
                ->update(['status' => match ($status) {
                    'failed' => CampaignRecipient::FAILED,
                    'skipped' => CampaignRecipient::SKIPPED,
                    default => CampaignRecipient::DENIED,
                }, 'reason' => $reason, 'updated_at' => now()]);
        }
        // Clave de los envíos de una automatización: `run:{run}:{nodo}:{intento}`.
        if ($message->source_type === 'flow' && preg_match('/^run:([0-9A-Z]{26}):(.+):(\d+)$/', (string) $message->idempotency_key, $m) === 1) {
            $step = FlowRunStep::query()->where('run_id', $m[1])->where('node_id', $m[2])->where('attempt', (int) $m[3])->where('outcome', 'sent')->first();
            $step?->forceFill(['outcome' => $status === 'failed' ? 'failed' : 'denied', 'details' => ['reason' => $reason] + (array) ($step->details ?? [])])->save();
        }

        return true;
    }
}
