<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Convierte un lead de un formulario de anuncios en contacto + lead (rediseño v2 §11.3, modulos.md M18):
 *
 * - El contacto con `CaptureContact` (cifrado e índice ciego, misma identidad que el resto; origen
 *   `meta_lead_ads:{formulario}`, `google_lead_form:{formulario}` o `linkedin_lead_form:{formulario}`), sin
 *   consentimientos de por sí.
 * - **Consentimiento de marketing solo si el formulario trae una casilla o una pregunta asignada a un canal** (en el
 *   panel, por formulario) y la persona la marcó o dijo que sí; se registra con su prueba (plataforma, formulario,
 *   lead, pregunta, respuesta y el texto que vio). Sin eso, el lead entra sin consentimiento de marketing: solo se le
 *   puede responder 1:1 (cumplimiento.md §4.1, información pedida por el consumidor).
 * - El lead por `LeadIntake` con origen `meta_lead_ads`, `google_lead_form` o `linkedin_lead_form` (eventos.md v8 y
 *   v16), referencia `lal_…`, la
 *   campaña, el conjunto o grupo, el anuncio, el formulario y el gclid (para la conversión offline que ya existe), con
 *   el puntaje, el vendedor y el aviso de siempre.
 * - **Nunca se pierde por un dato malo (0.69.5):** un correo o un teléfono que no sirven se dejan fuera y el lead se
 *   guarda igual; sin ninguno de los dos, la persona se crea solo con su nombre (`contactWithoutData`). Lo que faltó
 *   queda en `data.warnings` (se ve en «Últimos leads de anuncios»). Un lead de la herramienta de pruebas de Meta se
 *   guarda igual, con `is_test`, el nombre «Lead de prueba» si no trajo uno y `source.test` en el lead.
 *
 * - **Recuperado (0.80.0, `lead_ad_leads.recovered`):** entra con su fecha real y `source.recovered`, sin automatizaciones,
 *   avisos ni IA. Si esa persona pidió borrar sus datos, no se guarda nada: la fila queda `skipped` para no traerla otra vez.
 *
 * Debe correr dentro del contexto del espacio de trabajo.
 */
final class ImportAdLead
{
    public function __construct(
        private readonly CaptureContact $capture,
        private readonly RecordConsent $consents,
        private readonly LeadIntake $leads,
    ) {}

    public function handle(Workspace $workspace, LeadAdSource $source, LeadAdLead $row, AdLeadData $data): LeadAdLead
    {
        $origin = self::origin($row->platform);
        $formId = $data->formId ?? $row->form_id;
        $form = $source->form($formId);
        $data = $data->without($form['skip']);
        $email = $data->email();
        $phone = $data->phone();
        [$first, $last] = $data->names();
        $at = $data->createdAt ?? CarbonImmutable::instance($row->received_at);
        $country = $workspace->setting('default_phone_country', $workspace->country);
        $validPhone = Phone::toE164($phone, is_string($country) && $country !== '' ? $country : 'CO');
        if ($row->recovered && ($data->test || self::erased($workspace, $email, $validPhone))) {
            $row->forceFill($data->test ? ['status' => 'test', 'is_test' => true] : ['status' => 'skipped', 'data' => null, 'error' => __('Esta persona pidió borrar sus datos: no se guardó.')])
                ->forceFill(['processed_at' => now()])->save();

            return $row;
        }
        $row->forceFill([
            'form_id' => $formId !== null ? mb_substr($formId, 0, 64) : null,
            'campaign_id' => $data->campaignId !== null ? mb_substr($data->campaignId, 0, 64) : $row->campaign_id,
            'adset_id' => $data->adsetId !== null ? mb_substr($data->adsetId, 0, 64) : $row->adset_id,
            'ad_id' => $data->adId !== null ? mb_substr($data->adId, 0, 64) : $row->ad_id,
            'data' => $data->toArray(),
        ]);
        // Un correo o un teléfono que no sirve no impide guardar el lead (0.69.5): se guarda sin ese dato y con el aviso.
        $warnings = array_values(array_filter([
            $data->test ? __('Lead de prueba de Meta: los datos de ejemplo de la herramienta de pruebas no se guardaron.') : null,
            $email === null && $data->givenEmail() ? __('El correo del formulario no es válido: el lead se guardó sin correo.') : null,
            $phone !== null && $validPhone === null ? __('El teléfono del formulario no es válido: el lead se guardó sin teléfono.') : null,
            ! $data->test && ! $data->givenEmail() && $phone === null ? __('El formulario no trajo correo ni teléfono: el lead se guardó sin ellos.') : null,
        ]));
        if ($data->test && $first === null) {
            $first = (string) __('Lead de prueba');
        }
        $contact = null;
        if ($email !== null || $validPhone !== null) {
            try {
                $contact = $this->capture->handle($workspace, BookingSettings::site($workspace), new CaptureInput(
                    source: mb_substr($origin.':'.($formId ?? '-'), 0, 64), email: $email, phone: $validPhone, firstName: $first, lastName: $last,
                    verified: true, // llega firmado por la plataforma de anuncios
                    at: $row->recovered ? $at : null,
                ))->contact;
            } catch (InvalidArgumentException) {
                $contact = null; // un dato que la captura no acepta: sigue sin él
            }
        }
        $contact ??= $this->contactWithoutData($workspace, $row, $first, $last, $at);

        // Consentimiento: solo la casilla o la pregunta asignada al canal, marcada o respondida con un sí.
        $granted = [];
        foreach ($form['consent'] as $rule) {
            $channel = $rule['channel'];
            $reachable = $channel === 'email' ? $contact->email !== null : $contact->phone !== null;
            if (! $reachable || ! in_array($channel, ['email', 'whatsapp', 'sms'], true) || ! $data->accepted($rule['key'])) {
                continue;
            }
            $this->consents->handle($workspace, $contact->id, $channel, 'marketing', 'granted', $origin, null, $at, array_filter([
                'platform' => $row->platform,
                'form_id' => $formId,
                'lead' => $row->external_id,
                'question' => $rule['key'],
                'answer' => array_key_exists(AdLeadData::key($rule['key']), $data->checkboxes) ? 'checked' : ($data->answers[AdLeadData::key($rule['key'])] ?? null),
                'text' => $rule['text'] ?? null,
                'campaign_id' => $data->campaignId,
                'ad_id' => $data->adId,
                'created_time' => $at->toIso8601String(),
            ]), publish: ! $row->recovered);
            $granted[] = $channel;
        }

        $sourceData = $this->source($row, $data, $form['name'] ?? $data->formName) + ($data->test ? ['test' => '1'] : []) + ($row->recovered ? ['recovered' => '1'] : []);
        if ($contact->getAttribute('first_source') === null) {
            $contact->forceFill(['first_source' => array_filter([
                'channel' => $sourceData['channel'], 'utm_source' => $sourceData['utm_source'] ?? null, 'utm_medium' => $sourceData['utm_medium'] ?? null,
                'utm_campaign' => $sourceData['utm_campaign'] ?? null, 'at' => $at->toIso8601String(), 'via' => $origin,
            ])])->save();
        }
        $serviceKey = $form['service_key'] !== null ? AdLeadData::key($form['service_key']) : null;
        $leadId = $this->leads->capture(new LeadIntakeInput(
            workspaceId: $workspace->id,
            contactId: $contact->id,
            origin: $origin,
            originRef: $row->publicId(),
            service: $serviceKey !== null ? ($data->answers[$serviceKey] ?? null) : null,
            source: $sourceData,
            siteId: BookingSettings::site($workspace)?->id,
            message: $data->message(),
            recoveredAt: $row->recovered ? $at : null,
        ));
        $row->forceFill([
            'status' => 'processed', 'error' => null, 'contact_id' => $contact->id, 'lead_id' => $leadId, 'is_test' => $row->is_test || $data->test,
            'consents' => array_values(array_unique($granted)), 'processed_at' => now(),
            'data' => $data->toArray() + ($warnings !== [] ? ['warnings' => $warnings] : []),
        ])->save();
        $source->forceFill(['last_lead_at' => $row->recovered ? $at->max($source->last_lead_at ?? $at) : now()])->save();

        return $row;
    }

    /** ¿Pidió borrar sus datos? (`Suppression::ERASED`) Traer un lead de antes de eso los devolvería. */
    private static function erased(Workspace $workspace, ?string $email, ?string $phone): bool
    {
        $values = array_values(array_filter([
            $email !== null ? BlindIndex::email($workspace->id, $email) : null,
            $phone !== null ? BlindIndex::phone($workspace->id, $phone) : null,
        ]));

        return $values !== [] && Suppression::query()->where('reason', Suppression::ERASED)->whereIn('value_bidx', $values)->exists();
    }

    /**
     * La persona de un lead sin correo ni teléfono que sirvan (0.69.5): se crea con el nombre que trajo y queda unida al
     * lead por una identidad `external` (`lead_ad:{plataforma}:{id}`), así reprocesarlo no crea otra.
     */
    private function contactWithoutData(Workspace $workspace, LeadAdLead $row, ?string $first, ?string $last, CarbonImmutable $at): Contact
    {
        $value = mb_substr('lead_ad:'.$row->platform.':'.$row->external_id, 0, 128);
        $owner = ContactIdentity::query()->where('type', 'external')->where('value', $value)->value('contact_id');
        $contact = is_string($owner) ? Contact::query()->find($owner) : null;
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }
        if ($contact !== null) {
            return $contact;
        }

        return DB::transaction(function () use ($workspace, $value, $first, $last, $at): Contact {
            $first = $first !== null ? mb_substr(trim($first), 0, 80) : null;
            $last = $last !== null ? mb_substr(trim($last), 0, 80) : null;
            $contact = Contact::query()->create([
                'workspace_id' => $workspace->id,
                'first_name' => $first,
                'last_name' => $last,
                'name_prefix_bidx' => $first !== null ? IdentityResolver::namePrefixes($workspace->id, trim($first.' '.($last ?? ''))) : null,
                'lifecycle_stage' => 'lead',
                'first_seen_at' => $at,
                'last_seen_at' => $at,
            ]);
            ContactIdentity::query()->insertOrIgnore([
                'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
                'type' => 'external', 'value' => $value, 'first_seen_at' => $at, 'last_seen_at' => $at,
            ]);

            return $contact;
        });
    }

    /**
     * El origen del lead y del contacto según la plataforma del formulario.
     *
     * @return 'meta_lead_ads'|'linkedin_lead_form'|'google_lead_form'
     */
    public static function origin(string $platform): string
    {
        return match ($platform) {
            LeadAdSource::META => 'meta_lead_ads',
            LeadAdSource::LINKEDIN => 'linkedin_lead_form',
            default => 'google_lead_form',
        };
    }

    /**
     * De dónde vino el lead (sin datos personales): canal, UTM equivalentes, campaña, conjunto o grupo, anuncio,
     * formulario, gclid y, en LinkedIn, la URN de la respuesta (la conversión del lead ganado la usa para cruzarlo).
     *
     * @return array<string, string>
     */
    private function source(LeadAdLead $row, AdLeadData $data, ?string $formName): array
    {
        $meta = $row->platform === LeadAdSource::META;
        $network = strtolower((string) $data->network);
        if ($row->platform === LeadAdSource::LINKEDIN) {
            return array_filter([
                'channel' => 'paid_linkedin',
                'utm_source' => 'linkedin',
                'utm_medium' => 'paid_social',
                'utm_campaign' => $data->campaignName ?? $data->campaignId,
                'campaign_id' => $data->campaignId,
                'ad_id' => $data->adId,
                'form_id' => 'linkedin:'.($data->formId ?? $row->form_id ?? '-'),
                'form_name' => $formName !== null ? mb_substr($formName, 0, 200) : null,
                'li_lead' => $data->leadUrn,
            ], fn ($v) => $v !== null && $v !== '');
        }

        return array_filter([
            'channel' => $meta ? ($data->organic ? 'organic_social' : 'paid_meta') : 'paid_google',
            'utm_source' => $meta ? ($network === 'ig' || $network === 'instagram' ? 'instagram' : 'facebook') : 'google',
            'utm_medium' => $meta ? ($data->organic ? 'social' : 'paid_social') : 'cpc',
            'utm_campaign' => $data->campaignName ?? $data->campaignId,
            'campaign_id' => $data->campaignId,
            'adset_id' => $data->adsetId,
            'adset_name' => $data->adsetName,
            'ad_id' => $data->adId,
            'ad_name' => $data->adName,
            'form_id' => ($meta ? 'meta:' : 'google:').($data->formId ?? $row->form_id ?? '-'),
            'form_name' => $formName !== null ? mb_substr($formName, 0, 200) : null,
            'gclid' => $data->gclid,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
