<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Listeners;

use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Primera respuesta de un lead (M18): el primer mensaje que una persona del equipo
 * o la IA le escribe al contacto desde la bandeja (`source_type = inbox`) o desde la
 * app de WhatsApp Business del celular (`business_app`, coexistencia) marca
 * `first_response_at` del lead abierto. Mover el lead de la primera etapa también
 * la marca (ChangeLeadStage). El historial copiado al conectar (`history`) no cuenta.
 */
final class FirstResponseListener
{
    /** @var list<string> */
    public const SOURCES = ['inbox', BusinessAppMessages::ECHO];

    public function __construct(private readonly CurrentWorkspace $current) {}

    public function created(Message $message): void
    {
        // La bienvenida o la ausencia automática (0.32.0, `AutoReply`) no es una respuesta de una persona.
        if ($message->direction !== 'out' || ! in_array($message->source_type, self::SOURCES, true) || $message->contact_id === null
            || str_starts_with((string) $message->idempotency_key, AutoReply::KEY_PREFIX)) {
            return;
        }
        $workspace = Workspace::query()->find($message->workspace_id);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($message): void {
            $lead = Lead::query()->where('contact_id', $message->contact_id)->whereNull('won_at')->whereNull('lost_at')
                ->whereNull('first_response_at')->orderByDesc('created_at')->first();
            if ($lead === null) {
                return;
            }
            // Lo que esperó unos segundos por si lo deshacían cuenta desde el clic (0.88.0, `HeldSends`).
            $clicked = ((array) $message->payload)['clicked_at'] ?? null;
            $lead->forceFill(['first_response_at' => is_string($clicked) ? CarbonImmutable::parse($clicked)->utc() : now(), 'last_activity_at' => now()])->save();
            LeadActivity::log($lead, 'message', 'system', ['first_response' => true, 'channel' => $message->channel->value]);
        });
    }
}
