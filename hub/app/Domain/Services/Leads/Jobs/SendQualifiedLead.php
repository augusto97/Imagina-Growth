<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Jobs;

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Audiences\AudienceEligibility;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadEvents;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El aviso de lead calificado a Meta (0.46.0, modulos.md M18): cuando un lead entra a la etapa marcada como calificada
 * (`StageRules::qualifiedStage`), Meta recibe `QualifiedLead`, una señal intermedia que le ayuda a optimizar los anuncios
 * con pocas ventas al mes. Una vez por lead (`leads.qualified_conversion_at` y un candado por destino) y con el mismo
 * consentimiento de las audiencias (`AudienceEligibility`). Sale por el primer camino que aplica:
 *
 * 1. **Anuncio de clic a WhatsApp:** el lead llegó por un anuncio con `ctwa_clid` hace `CTWA_DAYS` días o menos a un
 *    número oficial → Conversions API for Business Messaging por `MetaMessagingTarget` (0.69.9): el conjunto de datos de
 *    la cuenta de WhatsApp Business del número y su token con `whatsapp_business_manage_events`, una sola vez por
 *    número (Meta no quita los repetidos). Imagina Whats y Zender no tienen anuncios de clic a WhatsApp: siguen al
 *    camino 2 o 3 y, sin ninguno, queda `whatsapp_unofficial`.
 * 2. **Formulario de un anuncio de Meta:** el lead vino de un `lead_ad_leads` de Meta → integración de leads de un CRM
 *    (`MetaCapiTarget::crmLead`: `system_generated`, `user_data.lead_id`, `custom_data.event_source = crm`).
 * 3. **Clic de un anuncio en el sitio:** el lead tiene `fbclid` → `system_generated` con el `fbc`.
 *
 * Si no hay ninguno, no se manda nada (Meta no lo podría unir con un anuncio) y queda en la actividad del lead. Sin un
 * destino de Meta activo que mande `lead.qualified` no hace nada ni lo marca.
 */
final class SendQualifiedLead implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const EVENT = 'lead.qualified';

    /** El nombre del evento en Meta (también en `igr-measurement.meta_business_messaging_events`). */
    public const META_EVENT = 'QualifiedLead';

    /** Hasta cuántos días después de llegar del anuncio vale el `ctwa_clid` **[verificar]**. */
    public const CTWA_DAYS = 7;

    public int $tries = 3;

    public function __construct(public string $workspaceIdValue, public string $leadId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(MetaCapiTarget $meta, ?MetaMessagingTarget $messaging = null): void
    {
        $messaging ??= app(MetaMessagingTarget::class);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $lead = Lead::query()->find($this->leadId);
        if ($workspace === null || $lead === null || $lead->getAttribute('qualified_conversion_at') !== null) {
            return;
        }
        $pipeline = Pipelines::for($lead);
        if (StageRules::qualifiedStage($pipeline) === null) {
            return;
        }
        $contact = Contact::query()->find($lead->contact_id);
        // Sin un destino de Meta que mande este evento no hay a quién avisar: nada queda marcado, así cuenta si se
        // conecta Meta después y el lead vuelve a entrar.
        $destinations = AdDestination::query()->where('status', 'active')->get()
            ->filter(fn (AdDestination $d) => $d->platform === Platform::Meta && $d->sends(self::EVENT))->values();
        $web = $destinations->filter(fn (AdDestination $d) => $meta->supports($d, self::EVENT))->values();
        if ($contact === null || $destinations->isEmpty()) {
            return;
        }
        $eligible = AudienceEligibility::apply(DB::table('contacts as c')->where('c.workspace_id', $workspace->id)->where('c.id', $contact->id), $workspace)->exists();
        if (! $eligible) {
            $this->finish($lead, ['status' => 'skipped', 'reason' => 'consent']);

            return;
        }
        $route = $this->route($workspace, $lead);
        if ($route['kind'] === 'none') {
            $this->finish($lead, ['status' => 'skipped', 'reason' => $route['reason'] ?? 'no_ad']);

            return;
        }
        if ($route['kind'] !== 'whatsapp' && $web->isEmpty()) {
            return;
        }
        $input = $this->input($workspace, $lead, $contact, $route);
        $queued = $route['kind'] === 'whatsapp'
            ? $this->queueMessaging($messaging, $workspace, $destinations->first(), $input, (string) ($route['account_id'] ?? ''))
            : $this->queueWeb($meta, $workspace, $web->all(), $input, $route);
        $this->finish($lead, ['status' => $queued === 0 ? 'already' : 'queued', 'platforms' => $queued === 0 ? [] : ['meta'], 'route' => $route['kind'], 'event' => self::META_EVENT]);
    }

    /**
     * El evento de mensajería sale una sola vez por número (no por destino): va al conjunto de datos de su cuenta de
     * WhatsApp Business y Meta no quita los repetidos. El primer destino de Meta es el ancla del registro y del error.
     */
    private function queueMessaging(MetaMessagingTarget $messaging, Workspace $workspace, ?AdDestination $anchor, ConversionInput $input, string $accountId): int
    {
        $account = ChannelAccount::query()->where('workspace_id', $workspace->id)->whereKey($accountId)->first();
        if ($anchor === null || $account === null || ! Cache::add(RedisKey::for($workspace->id, "conv:{$account->id}:".MetaMessagingTarget::KEY.":{$input->eventId}"), 1, now()->addDays(30))) {
            return 0;
        }
        $payload = $messaging->envelope($account, $input, self::META_EVENT);
        $this->dispatchTo($workspace, $anchor, $messaging->key(), $payload, $messaging->matchKeys($payload), $input);

        return 1;
    }

    /**
     * @param  array<int, AdDestination>  $destinations
     * @param  array{kind: string, lead_ad_id?: string, fbclid?: string}  $route
     */
    private function queueWeb(MetaCapiTarget $meta, Workspace $workspace, array $destinations, ConversionInput $input, array $route): int
    {
        $queued = 0;
        foreach ($destinations as $destination) {
            if (! Cache::add(RedisKey::for($workspace->id, "conv:{$destination->id}:meta_capi:{$input->eventId}"), 1, now()->addDays(30))) {
                continue;
            }
            $payload = $meta->build($input, $destination);
            $payload['event_name'] = self::META_EVENT;
            unset($payload['event_source_url']);
            if ($route['kind'] === 'lead_ad' && isset($route['lead_ad_id'])) {
                $payload = MetaCapiTarget::crmLead($payload, $route['lead_ad_id'], self::META_EVENT);
            }
            $this->dispatchTo($workspace, $destination, $meta->key(), $payload, $meta->matchKeys($payload), $input);
            $queued++;
        }

        return $queued;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $matchKeys
     */
    private function dispatchTo(Workspace $workspace, AdDestination $destination, string $target, array $payload, array $matchKeys, ConversionInput $input): void
    {
        DeliverConversion::dispatch($workspace->id, $destination->id, $target, $payload, [
            'source_event_id' => $input->eventId,
            'source_event' => self::EVENT,
            'conversion' => self::META_EVENT,
            'contact_id' => $input->contactId,
            'match_keys' => $matchKeys,
            'first_attempt_at' => time(),
            'attempt' => 1,
        ])->onQueue(Platform::Meta->queue());
    }

    /**
     * Por dónde se le puede decir a Meta: el clic del anuncio de WhatsApp (solo un número oficial), el lead del
     * formulario de Meta o el fbclid. `none` con el motivo si no hay ninguno.
     *
     * @return array{kind: 'whatsapp'|'lead_ad'|'click'|'none', ctwa_clid?: string, account_id?: string, lead_ad_id?: string, fbclid?: string, reason?: string}
     */
    private function route(Workspace $workspace, Lead $lead): array
    {
        $unofficial = false;
        $arrival = AdChatArrival::query()->where('workspace_id', $workspace->id)->where('contact_id', $lead->contact_id)
            ->where('channel', 'whatsapp')->where('has_click_id', true)->where('arrived_at', '>=', now()->subDays(self::CTWA_DAYS))
            ->orderByDesc('arrived_at')->first();
        if ($arrival !== null) {
            $message = Message::query()->where('workspace_id', $workspace->id)->find($arrival->message_id);
            $clid = $message !== null ? (((array) $message->payload)['ctwa_clid'] ?? null) : null;
            $account = $this->account($workspace, $arrival, $message);
            if (is_string($clid) && $clid !== '' && $account !== null && MetaMessagingTarget::eligible($account)) {
                return ['kind' => 'whatsapp', 'ctwa_clid' => $clid, 'account_id' => $account->id];
            }
            $unofficial = $account !== null && $account->isUnofficial();
        }
        $leadAdId = LeadAdLead::metaLeadId($workspace->id, $lead->id);
        if ($leadAdId !== null) {
            return ['kind' => 'lead_ad', 'lead_ad_id' => $leadAdId];
        }
        $fbclid = $lead->source['fbclid'] ?? null;
        if (is_string($fbclid) && $fbclid !== '') {
            return ['kind' => 'click', 'fbclid' => $fbclid];
        }

        return ['kind' => 'none', 'reason' => $unofficial ? 'whatsapp_unofficial' : 'no_ad'];
    }

    /** El número que recibió el chat del anuncio. */
    private function account(Workspace $workspace, AdChatArrival $arrival, ?Message $message): ?ChannelAccount
    {
        $accountId = $message?->channel_account_id;
        if ($accountId === null && $arrival->conversation_id !== null) {
            $accountId = Conversation::query()->where('workspace_id', $workspace->id)->whereKey($arrival->conversation_id)->value('channel_account_id');
        }

        return is_string($accountId) ? ChannelAccount::query()->where('workspace_id', $workspace->id)->whereKey($accountId)->first() : null;
    }

    /** @param array{kind: string, ctwa_clid?: string, fbclid?: string} $route */
    private function input(Workspace $workspace, Lead $lead, Contact $contact, array $route): ConversionInput
    {
        $fbclid = $route['fbclid'] ?? null;
        $site = $lead->site_id !== null ? Site::query()->find($lead->site_id) : null;
        $at = $lead->stage_changed_at ?? now();

        return new ConversionInput(
            workspaceId: $workspace->id,
            siteId: (string) ($lead->site_id ?? ''),
            event: self::EVENT,
            eventId: LeadEvents::eventId($workspace->id, 'qualified:'.$lead->id),
            occurredAt: $at->getTimestamp(),
            sourceUrl: $site?->url,
            referrer: null,
            ip: null,
            userAgent: null,
            contactId: $contact->id,
            anonymousId: null,
            sessionId: null,
            defaultCountry: (string) ($workspace->setting('default_phone_country') ?? $workspace->country),
            email: $contact->email,
            phone: $contact->phone,
            firstName: $contact->first_name,
            lastName: $contact->last_name,
            city: is_string($contact->getAttribute('city')) ? $contact->getAttribute('city') : null,
            state: is_string($contact->getAttribute('region_code')) ? $contact->getAttribute('region_code') : null,
            country: is_string($contact->getAttribute('country')) ? $contact->getAttribute('country') : $workspace->country,
            fbc: $fbclid !== null && $lead->created_at !== null ? 'fb.1.'.$lead->created_at->getTimestampMs().'.'.$fbclid : null,
            fbclid: $fbclid,
            value: $lead->value_ws,
            currency: $workspace->currency,
            ctwaClid: $route['ctwa_clid'] ?? null,
            consentGranted: true,
        );
    }

    /** @param array<string, mixed> $data */
    private function finish(Lead $lead, array $data): void
    {
        $lead->forceFill(['qualified_conversion_at' => now()])->save();
        LeadActivity::log($lead, 'conversion', 'system', ['kind' => 'qualified'] + $data);
    }
}
