<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Jobs;

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Audiences\AudienceEligibility;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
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
 * 1. **Anuncio de clic a WhatsApp:** el lead llegó por un anuncio con `ctwa_clid` hace `CTWA_DAYS` días o menos →
 *    Conversions API for Business Messaging (`action_source = business_messaging`, `messaging_channel = whatsapp`, con
 *    el `ctwa_clid` y el ID de la cuenta de WhatsApp Business del número). **[verificar]** el dataset del destino debe
 *    estar enlazado a esa cuenta de WhatsApp Business.
 * 2. **Formulario de un anuncio de Meta:** el lead vino de un `lead_ad_leads` de Meta → integración de leads de un CRM
 *    (`action_source = system_generated`, `user_data.lead_id` = el ID del lead de Meta, `custom_data.event_source = crm`).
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

    /** El nombre del CRM que ve Meta en la integración de leads. */
    public const CRM_NAME = 'Imagina Growth';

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

    public function handle(MetaCapiTarget $meta): void
    {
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
            ->filter(fn (AdDestination $d) => $d->sends(self::EVENT) && $meta->supports($d, self::EVENT));
        if ($contact === null || $destinations->isEmpty()) {
            return;
        }
        $eligible = AudienceEligibility::apply(DB::table('contacts as c')->where('c.workspace_id', $workspace->id)->where('c.id', $contact->id), $workspace)->exists();
        if (! $eligible) {
            $this->finish($lead, ['status' => 'skipped', 'reason' => 'consent']);

            return;
        }
        $route = $this->route($workspace, $lead);
        if ($route === null) {
            $this->finish($lead, ['status' => 'skipped', 'reason' => 'no_ad']);

            return;
        }
        $input = $this->input($workspace, $lead, $contact, $route);
        $queued = 0;
        foreach ($destinations as $destination) {
            if (! Cache::add(RedisKey::for($workspace->id, "conv:{$destination->id}:meta_capi:{$input->eventId}"), 1, now()->addDays(30))) {
                continue;
            }
            $payload = $this->payload($meta, $input, $destination, $route);
            DeliverConversion::dispatch($workspace->id, $destination->id, $meta->key(), $payload, [
                'source_event_id' => $input->eventId,
                'source_event' => self::EVENT,
                'conversion' => self::META_EVENT,
                'contact_id' => $contact->id,
                'match_keys' => $meta->matchKeys($payload),
                'first_attempt_at' => time(),
                'attempt' => 1,
            ])->onQueue($meta->platform()->queue());
            $queued++;
        }
        $this->finish($lead, ['status' => $queued === 0 ? 'already' : 'queued', 'platforms' => $queued === 0 ? [] : ['meta'], 'route' => $route['kind'], 'event' => self::META_EVENT]);
    }

    /**
     * Por dónde se le puede decir a Meta: el clic del anuncio de WhatsApp, el lead del formulario de Meta o el fbclid.
     *
     * @return array{kind: 'whatsapp'|'lead_ad'|'click', ctwa_clid?: string, waba_id?: string|null, lead_ad_id?: string, fbclid?: string}|null
     */
    private function route(Workspace $workspace, Lead $lead): ?array
    {
        $arrival = AdChatArrival::query()->where('workspace_id', $workspace->id)->where('contact_id', $lead->contact_id)
            ->where('channel', 'whatsapp')->where('has_click_id', true)->where('arrived_at', '>=', now()->subDays(self::CTWA_DAYS))
            ->orderByDesc('arrived_at')->first();
        if ($arrival !== null) {
            $message = Message::query()->where('workspace_id', $workspace->id)->find($arrival->message_id);
            $clid = $message !== null ? (((array) $message->payload)['ctwa_clid'] ?? null) : null;
            if (is_string($clid) && $clid !== '') {
                return ['kind' => 'whatsapp', 'ctwa_clid' => $clid, 'waba_id' => $this->wabaId($workspace, $arrival, $message)];
            }
        }
        $adLead = LeadAdLead::query()->where('workspace_id', $workspace->id)->where('lead_id', $lead->id)->where('platform', 'meta')
            ->where('is_test', false)->orderByDesc('received_at')->first();
        if ($adLead !== null && preg_match('/^\d{6,20}$/', $adLead->external_id) === 1) {
            return ['kind' => 'lead_ad', 'lead_ad_id' => $adLead->external_id];
        }
        $fbclid = $lead->source['fbclid'] ?? null;
        if (is_string($fbclid) && $fbclid !== '') {
            return ['kind' => 'click', 'fbclid' => $fbclid];
        }

        return null;
    }

    private function wabaId(Workspace $workspace, AdChatArrival $arrival, ?Message $message): ?string
    {
        $accountId = $message?->channel_account_id;
        if ($accountId === null && $arrival->conversation_id !== null) {
            $accountId = Conversation::query()->where('workspace_id', $workspace->id)->whereKey($arrival->conversation_id)->value('channel_account_id');
        }
        $account = is_string($accountId) ? ChannelAccount::query()->where('workspace_id', $workspace->id)->whereKey($accountId)->first() : null;
        $waba = $account?->credential('waba_id');

        return is_string($waba) && $waba !== '' ? $waba : null;
    }

    /**
     * @param  array{kind: string, ctwa_clid?: string, waba_id?: string|null, lead_ad_id?: string, fbclid?: string}  $route
     * @return array<string, mixed>
     */
    private function payload(MetaCapiTarget $meta, ConversionInput $input, AdDestination $destination, array $route): array
    {
        if ($route['kind'] === 'whatsapp') {
            return $meta->buildBusinessMessaging($input, self::META_EVENT, $route['waba_id'] ?? null);
        }
        $payload = $meta->build($input, $destination);
        $payload['event_name'] = self::META_EVENT;
        unset($payload['event_source_url']);
        if ($route['kind'] === 'lead_ad') {
            $payload['user_data'] = ['lead_id' => (int) ($route['lead_ad_id'] ?? 0)] + (array) $payload['user_data'];
            $payload['custom_data'] = ['event_source' => 'crm', 'lead_event_source' => self::CRM_NAME] + (array) ($payload['custom_data'] ?? []);
        }

        return $payload;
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
