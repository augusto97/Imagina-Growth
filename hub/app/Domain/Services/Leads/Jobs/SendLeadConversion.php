<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Jobs;

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Audiences\AudienceEligibility;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
use App\Domain\Measurement\Conversions\TargetRegistry;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadEvents;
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
 * Conversión offline de un lead ganado (M18): `lead.won` con su valor va a Meta
 * (Conversions API, `action_source = system_generated`) y a Google Ads (Data
 * Manager API, acción de conversión «lead ganado» con el gclid si se conoce),
 * para que los anuncios optimicen hacia leads que se vuelven clientes.
 *
 * - Una vez por lead (`leads.offline_conversion_at` y un candado por destino).
 * - Consentimiento como en las audiencias (AudienceEligibility, cumplimiento.md
 *   §3.3): en modo estricto exige el consentimiento `ads` concedido; si no, basta
 *   con que no lo haya revocado.
 * - Correo y teléfono salen con hash (eventos.md §7); el ID del evento es
 *   determinista, así la plataforma deduplica un reenvío.
 * - Solo destinos que tienen `lead.won` activo (por defecto sí) y los objetivos
 *   que lo soportan (Meta CAPI, Data Manager y, con su regla de conversión, la
 *   Conversions API de LinkedIn con el li_fat_id o la respuesta del formulario;
 *   GA4 y TikTok no).
 * - Meta (0.69.9): un lead de un formulario de Meta Lead Ads sale como evento de
 *   la integración de leads de un CRM (`META_CRM_EVENT` con `lead_id`,
 *   `event_source = crm` y `lead_event_source`, `MetaCapiTarget::crmLead`); los
 *   demás, como `Purchase` solo si el lead tiene valor (una compra sin valor
 *   enseña mal a los anuncios): sin valor, Meta queda en `skipped` (`no_value`).
 * - Anuncio de clic a WhatsApp (0.75.0): si la persona llegó por uno, el `Purchase` sale por el chat (`ChatConversions`)
 *   en lugar de ir a los destinos de Meta. Una venta, un solo aviso.
 */
final class SendLeadConversion implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const EVENT = 'lead.won';

    /** La etapa final de la integración de leads de un CRM de Meta (el nombre de su ejemplo). */
    public const META_CRM_EVENT = 'Converted';

    private const TARGETS = ['meta_capi', 'google_data_manager', 'linkedin_capi'];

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

    public function handle(TargetRegistry $targets, ?ChatConversions $chats = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $lead = Lead::query()->find($this->leadId);
        if ($workspace === null || $lead === null || $lead->won_at === null || $lead->offline_conversion_at !== null) {
            return;
        }
        $contact = Contact::query()->find($lead->contact_id);
        if ($contact === null) {
            return;
        }
        $eligible = AudienceEligibility::apply(DB::table('contacts as c')->where('c.workspace_id', $workspace->id)->where('c.id', $contact->id), $workspace)->exists();
        if (! $eligible) {
            LeadActivity::log($lead, 'conversion', 'system', ['status' => 'skipped', 'reason' => 'consent']);

            return;
        }
        $destinations = AdDestination::query()->where('status', 'active')->get()->filter(fn (AdDestination $d) => $d->sends(self::EVENT));
        $input = $this->input($workspace, $lead, $contact);
        $leadAdId = LeadAdLead::metaLeadId($workspace->id, $lead->id);
        $byChat = $leadAdId === null && ($chats ?? app(ChatConversions::class))->sale($workspace, $contact, self::EVENT, $input->eventId, $input->occurredAt,
            $input->value, $input->currency, $input->orderId, 'won:'.$lead->id);
        $queued = $byChat ? ['meta'] : [];
        $skipped = [];
        foreach ($destinations as $destination) {
            foreach (self::TARGETS as $key) {
                $target = $targets->all()[$key] ?? null;
                if ($target === null || ! $target->supports($destination, self::EVENT) || ($byChat && $key === 'meta_capi')) {
                    continue;
                }
                $payload = $target->build($input, $destination);
                if ($key === 'meta_capi') {
                    $payload = $this->metaPayload($payload, $leadAdId, $input);
                    if ($payload === null) {
                        $skipped['meta'] = 'no_value';

                        continue;
                    }
                }
                if (! Cache::add(RedisKey::for($workspace->id, "conv:{$destination->id}:{$key}:{$input->eventId}"), 1, now()->addDays(30))) {
                    continue;
                }
                DeliverConversion::dispatch($workspace->id, $destination->id, $key, $payload, [
                    'source_event_id' => $input->eventId,
                    'source_event' => self::EVENT,
                    'conversion' => $key === 'meta_capi'
                        ? (string) $payload['event_name']
                        : (string) (config('igr-measurement.events')[self::EVENT][$target->platform()->value] ?? self::EVENT),
                    'contact_id' => $contact->id,
                    'match_keys' => $target->matchKeys($payload),
                    'first_attempt_at' => time(),
                    'attempt' => 1,
                ])->onQueue($target->platform()->queue());
                $queued[] = $target->platform()->value;
            }
        }
        $lead->forceFill(['offline_conversion_at' => now()])->save();
        $status = $queued !== [] ? 'queued' : ($skipped !== [] ? 'no_value' : 'no_destination');
        LeadActivity::log($lead, 'conversion', 'system', ['status' => $status, 'platforms' => array_values(array_unique($queued))] + ($skipped !== [] ? ['skipped' => $skipped] : []));
    }

    /**
     * El evento de Meta: de la integración de leads de un CRM si el lead vino de Meta Lead Ads (con o sin valor), si no
     * un `Purchase` solo con valor; null si no hay qué mandar.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function metaPayload(array $payload, ?string $leadAdId, ConversionInput $input): ?array
    {
        if ($leadAdId !== null) {
            return MetaCapiTarget::crmLead($payload, $leadAdId, self::META_CRM_EVENT);
        }

        return $input->value !== null && (float) $input->value > 0 ? $payload : null;
    }

    private function input(Workspace $workspace, Lead $lead, Contact $contact): ConversionInput
    {
        $fbclid = is_string($lead->source['fbclid'] ?? null) && $lead->source['fbclid'] !== '' ? $lead->source['fbclid'] : null;
        $site = $lead->site_id !== null ? Site::query()->find($lead->site_id) : null;
        $wonAt = $lead->won_at ?? now();

        return new ConversionInput(
            ...self::adSignals($lead),
            workspaceId: $workspace->id,
            siteId: (string) ($lead->site_id ?? ''),
            event: self::EVENT,
            eventId: LeadEvents::eventId($workspace->id, 'conversion:'.$lead->id),
            occurredAt: $wonAt->getTimestamp(),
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
            // Formato de Meta para el clic de un anuncio (fbc), con la fecha del lead.
            fbc: $fbclid !== null && $lead->created_at !== null ? 'fb.1.'.$lead->created_at->getTimestampMs().'.'.$fbclid : null,
            fbclid: $fbclid,
            value: $lead->value_ws,
            currency: $workspace->currency,
            orderId: $lead->publicId(),
            consentGranted: true,
        );
    }

    /**
     * Lo que trae el lead para que Google y LinkedIn lo unan con su anuncio: los clics y la respuesta del formulario. La
     * usan el lead ganado y el calificado (0.80.0).
     *
     * @return array{gclid: string|null, gbraid: string|null, wbraid: string|null, liFatId: string|null, linkedinLead: string|null, companyName: string|null, jobTitle: string|null}
     */
    public static function adSignals(Lead $lead): array
    {
        $source = $lead->source ?? [];
        $str = fn (string $k): ?string => is_string($source[$k] ?? null) && $source[$k] !== '' ? $source[$k] : null;
        $answers = self::adFormAnswers($lead);
        $linkedin = $str('li_lead');

        return [
            'gclid' => $str('gclid'),
            'gbraid' => $str('gbraid'),
            'wbraid' => $str('wbraid'),
            'liFatId' => $str('li_fat_id'),
            'linkedinLead' => $linkedin !== null && str_starts_with($linkedin, 'urn:li:leadGenFormResponse:') ? $linkedin : null,
            'companyName' => $answers['company_name'] ?? null,
            'jobTitle' => $answers['job_title'] ?? null,
        ];
    }

    /**
     * Empresa y cargo de la persona si el lead llegó de un formulario de anuncios que los preguntó (LinkedIn los trae).
     *
     * @return array<string, string>
     */
    private static function adFormAnswers(Lead $lead): array
    {
        $row = LeadAdLead::query()->where('workspace_id', $lead->workspace_id)->where('lead_id', $lead->id)->latest('id')->first();
        $answers = (array) (($row->data ?? [])['answers'] ?? []);

        return array_map(fn ($v) => mb_substr((string) $v, 0, 100), array_filter(array_intersect_key($answers, array_flip(['company_name', 'job_title'])), 'is_string'));
    }
}
