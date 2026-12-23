<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Jobs;

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Audiences\AudienceEligibility;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\ConversionTarget;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Measurement\Conversions\TargetRegistry;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El aviso de lead calificado a los anuncios (0.46.0, modulos.md M18): cuando un lead entra a la etapa marcada como calificada
 * (`StageRules::qualifiedStage`), Meta recibe `QualifiedLead`, una señal intermedia que le ayuda a optimizar los anuncios
 * con pocas ventas al mes. Una vez por lead (`leads.qualified_conversion_at` y un candado por destino) y con el mismo
 * consentimiento de las audiencias (`AudienceEligibility`). Sale por el primer camino que aplica:
 *
 * 1. **Anuncio de clic a WhatsApp:** el lead llegó por un anuncio con `ctwa_clid` hace `ChatConversions::LEAD_DAYS` días o
 *    menos a un número oficial → `ChatConversions` (0.75.0; su interruptor en Medición): el conjunto de datos de la cuenta
 *    de WhatsApp Business del número y su token con `whatsapp_business_manage_events`, una sola vez (Meta no quita los
 *    repetidos). Imagina Whats y Zender no tienen anuncios de clic a WhatsApp: siguen al
 *    camino 2 o 3 y, sin ninguno, queda `whatsapp_unofficial`.
 * 2. **Formulario de un anuncio de Meta:** el lead vino de un `lead_ad_leads` de Meta → integración de leads de un CRM
 *    (`MetaCapiTarget::crmLead`: `system_generated`, `user_data.lead_id`, `custom_data.event_source = crm`).
 * 3. **Clic de un anuncio en el sitio:** el lead tiene `fbclid` → `system_generated` con el `fbc`.
 *
 * Si no hay ninguno, no se manda nada (Meta no lo podría unir con un anuncio) y queda en la actividad del lead. Sin un
 * destino activo que mande `lead.qualified` (ni los avisos de los chats encendidos) no hace nada ni lo marca.
 *
 * 0.80.0: también sale a Google Ads (Data Manager, su acción «lead calificado») y a LinkedIn (su regla QUALIFIED_LEAD),
 * con los mismos datos que el lead ganado y solo si la persona eligió esa acción o esa regla.
 */
final class SendQualifiedLead implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const EVENT = 'lead.qualified';

    /** El nombre del evento en Meta (también en `igr-measurement.meta_business_messaging_events`). */
    public const META_EVENT = 'QualifiedLead';

    /** Los envíos de Google y LinkedIn que también lo aceptan (0.80.0), con su acción o su regla elegida. */
    private const OTHER_TARGETS = ['google_data_manager', 'linkedin_capi'];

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

    public function handle(MetaCapiTarget $meta, ?ChatConversions $chats = null, ?TargetRegistry $targets = null): void
    {
        $chats ??= app(ChatConversions::class);
        $targets ??= app(TargetRegistry::class);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $lead = Lead::query()->find($this->leadId);
        if ($workspace === null || $lead === null || $lead->getAttribute('qualified_conversion_at') !== null) {
            return;
        }
        $pipeline = Pipelines::for($lead);
        // Sin etapa calificada, o lo devolvieron antes de avisar (0.84.0, «Deshacer»).
        if (StageRules::qualifiedStage($pipeline) === null || ($lead->isOpen() && ! ChangeLeadStage::reachesQualified($pipeline, $lead->stage))) {
            return;
        }
        $contact = Contact::query()->find($lead->contact_id);
        $all = AdDestination::query()->where('status', 'active')->get()->filter(fn (AdDestination $d) => $d->sends(self::EVENT))->values();
        $destinations = $all->where('platform', Platform::Meta)->values();
        $others = $all->filter(fn (AdDestination $d) => $this->otherTargets($targets, $d) !== []);
        $toMeta = $destinations->isNotEmpty() || $chats->enabled($workspace, self::EVENT);
        // Sin un destino que mande este evento ni los avisos de los chats no hay a quién avisar: nada queda marcado, así
        // cuenta si se conecta una cuenta después y el lead vuelve a entrar.
        if ($contact === null || (! $toMeta && $others->isEmpty())) {
            return;
        }
        $eligible = AudienceEligibility::apply(DB::table('contacts as c')->where('c.workspace_id', $workspace->id)->where('c.id', $contact->id), $workspace)->exists();
        if (! $eligible) {
            $this->finish($lead, ['status' => 'skipped', 'reason' => 'consent']);

            return;
        }
        $platforms = $this->queueOthers($targets, $workspace, $others->all(), $lead, $contact);
        $data = $toMeta ? $this->toMeta($meta, $chats, $workspace, $lead, $contact, $destinations) : null;
        if ($platforms !== []) {
            $data = array_diff_key($data ?? [], ['reason' => true]);
            $data = ['status' => 'queued', 'platforms' => [...($data['platforms'] ?? []), ...$platforms]] + $data;
        }
        if ($data !== null) {
            $this->finish($lead, $data);
        }
    }

    /**
     * El aviso a Meta. Null si no hay nada que anotar: no se manda ni se sabe si debía salir.
     *
     * @param  Collection<int, AdDestination>  $destinations  los de Meta que mandan este evento
     * @return array<string, mixed>|null lo que queda en la actividad del lead
     */
    private function toMeta(MetaCapiTarget $meta, ChatConversions $chats, Workspace $workspace, Lead $lead, Contact $contact, Collection $destinations): ?array
    {
        $web = $destinations->filter(fn (AdDestination $d) => $meta->supports($d, self::EVENT))->values();
        $route = $this->route($workspace, $lead, $chats);
        if ($route['kind'] === 'whatsapp' && isset($route['arrival'])) {
            $at = ($lead->stage_changed_at ?? now())->getTimestamp();
            $sent = $chats->report($workspace, $contact, $route['arrival'], self::EVENT, LeadEvents::eventId($workspace->id, 'qualified:'.$lead->id), $at,
                $lead->value_ws, $workspace->currency, null, 'qualified:'.$lead->id);

            return ['status' => $sent === true ? 'queued' : 'already', 'platforms' => $sent === true ? ['meta'] : [], 'route' => 'whatsapp', 'event' => self::META_EVENT];
        }
        if ($web->isEmpty() && ($destinations->isEmpty() || $route['kind'] !== 'none')) {
            return null;
        }
        if ($route['kind'] === 'none') {
            // Con los avisos de los chats apagados a mano no se sabe si llegó de un anuncio: no se anota nada falso.
            return ChatConversions::chosen($workspace) === false ? null : ['status' => 'skipped', 'reason' => $route['reason'] ?? 'no_ad'];
        }
        $input = $this->input($workspace, $lead, $contact, $route);
        $queued = $this->queueWeb($meta, $workspace, $web->all(), $input, $route);

        return ['status' => $queued === 0 ? 'already' : 'queued', 'platforms' => $queued === 0 ? [] : ['meta'], 'route' => $route['kind'], 'event' => self::META_EVENT];
    }

    /** @return list<ConversionTarget> */
    private function otherTargets(TargetRegistry $targets, AdDestination $destination): array
    {
        return array_values(array_filter(array_intersect_key($targets->all(), array_flip(self::OTHER_TARGETS)), fn (ConversionTarget $t) => $t->supports($destination, self::EVENT)));
    }

    /**
     * Google Ads y LinkedIn, una vez por destino (0.80.0). Ellos encuentran el anuncio con el clic o con el correo y el teléfono.
     *
     * @param  array<int, AdDestination>  $destinations
     * @return list<string> las plataformas a las que sale
     */
    private function queueOthers(TargetRegistry $targets, Workspace $workspace, array $destinations, Lead $lead, Contact $contact): array
    {
        $input = $this->input($workspace, $lead, $contact, ['kind' => 'none']);
        $platforms = [];
        foreach ($destinations as $destination) {
            foreach ($this->otherTargets($targets, $destination) as $target) {
                if (! Cache::add(RedisKey::for($workspace->id, "conv:{$destination->id}:{$target->key()}:{$input->eventId}"), 1, now()->addDays(30))) {
                    continue;
                }
                $payload = $target->build($input, $destination);
                $platform = $target->platform();
                $this->dispatchTo($workspace, $destination, $target, $payload, (string) config('igr-measurement.events')[self::EVENT][$platform->value], $input);
                $platforms[] = $platform->value;
            }
        }

        return array_values(array_unique($platforms));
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
            $this->dispatchTo($workspace, $destination, $meta, $payload, self::META_EVENT, $input);
            $queued++;
        }

        return $queued;
    }

    /** @param array<string, mixed> $payload */
    private function dispatchTo(Workspace $workspace, AdDestination $destination, ConversionTarget $target, array $payload, string $name, ConversionInput $input): void
    {
        DeliverConversion::dispatch($workspace->id, $destination->id, $target->key(), $payload, [
            'source_event_id' => $input->eventId,
            'source_event' => self::EVENT,
            'conversion' => $name,
            'contact_id' => $input->contactId,
            'match_keys' => $target->matchKeys($payload),
            'first_attempt_at' => time(),
            'attempt' => 1,
        ])->onQueue($target->platform()->queue());
    }

    /**
     * Por dónde se le puede decir a Meta: el clic del anuncio de WhatsApp (solo un número oficial), el lead del
     * formulario de Meta o el fbclid. `none` con el motivo si no hay ninguno.
     *
     * @return array{kind: 'whatsapp'|'lead_ad'|'click'|'none', arrival?: array{ctwa_clid: string|null, account: ChannelAccount|null}, lead_ad_id?: string, fbclid?: string, reason?: string}
     */
    private function route(Workspace $workspace, Lead $lead, ChatConversions $chats): array
    {
        $unofficial = false;
        $arrival = $chats->enabled($workspace, self::EVENT) ? $chats->arrival($workspace, $lead->contact_id, ChatConversions::LEAD_DAYS) : null;
        if ($arrival !== null) {
            if ($arrival['ctwa_clid'] !== null && $arrival['account'] !== null && MetaMessagingTarget::eligible($arrival['account'])) {
                return ['kind' => 'whatsapp', 'arrival' => $arrival];
            }
            $unofficial = $arrival['account']?->isUnofficial() ?? false;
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

    /** @param array{kind: string, fbclid?: string} $route */
    private function input(Workspace $workspace, Lead $lead, Contact $contact, array $route): ConversionInput
    {
        $fbclid = $route['fbclid'] ?? null;
        $site = $lead->site_id !== null ? Site::query()->find($lead->site_id) : null;
        $at = $lead->stage_changed_at ?? now();

        return new ConversionInput(
            ...SendLeadConversion::adSignals($lead),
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
