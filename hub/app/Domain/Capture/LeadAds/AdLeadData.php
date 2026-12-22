<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Forms\FormAnswers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Un lead de un formulario de anuncios, con la misma forma para Meta, Google y LinkedIn: las respuestas por clave (el
 * nombre del campo en Meta, el `column_id` en minúsculas en Google, el campo estándar de LinkedIn en minúsculas o el
 * nombre de la pregunta propia), las casillas de Meta (`custom_disclaimer_responses`) y de LinkedIn (`consent_{id}`), el
 * formulario, la campaña, el conjunto o grupo, el anuncio y el gclid. Los datos sensibles que un formulario pueda pedir
 * (documento de identidad, fecha de nacimiento, género…) se descartan al leerlo: la plataforma no los guarda
 * (CLAUDE.md §3.9).
 */
final class AdLeadData
{
    /** Los datos de contacto: van al perfil, no a las respuestas. */
    public const CONTACT_FIELDS = ['email', 'work_email', 'phone_number', 'phone', 'work_phone_number', 'work_phone', 'full_name', 'first_name', 'last_name'];

    /**
     * Preguntas estándar de LinkedIn (`predefinedField`) → la clave de la plataforma, igual que las de Meta. `GENDER` no
     * está: es sensible y no se guarda. https://learn.microsoft.com/linkedin/marketing/lead-sync/leadsync
     */
    public const LINKEDIN_FIELDS = [
        'FIRST_NAME' => 'first_name', 'LAST_NAME' => 'last_name', 'EMAIL' => 'email', 'WORK_EMAIL' => 'work_email',
        'PHONE_NUMBER' => 'phone_number', 'WORK_PHONE_NUMBER' => 'work_phone_number', 'COMPANY_NAME' => 'company_name',
        'JOB_TITLE' => 'job_title', 'JOB_FUNCTION' => 'job_function', 'SENIORITY' => 'seniority', 'COMPANY_SIZE' => 'company_size',
        'INDUSTRY' => 'industry', 'COUNTRY' => 'country', 'STATE' => 'state', 'CITY' => 'city', 'ZIP_CODE' => 'zip_code',
        'LINKEDIN_PROFILE_LINK' => 'linkedin_profile', 'DEGREE' => 'degree', 'FIELD_OF_STUDY' => 'field_of_study', 'SCHOOL' => 'school',
        'START_DATE' => 'start_date', 'GRADUATION_DATE' => 'graduation_date',
    ];

    /** Un valor de ejemplo de la herramienta de pruebas de Meta Lead Ads. */
    private const META_TEST_VALUE = '/^<test lead:/i';

    /** Preguntas que no se guardan (minimización: sin documentos de identidad ni datos sensibles). */
    private const SENSITIVE = '/(c[eé]dula|\bnit\b|\bdni\b|\bcpf\b|\brfc\b|curp|\bssn\b|national_id|passport|pasaporte|date_of_birth|\bdob\b|birth|nacimiento|gender|g[eé]nero|marital|military|religion|religi[oó]n)/iu';

    /**
     * @param  array<string, string>  $answers
     * @param  array<string, string>  $labels  texto de cada pregunta
     * @param  array<string, bool>  $checkboxes
     */
    public function __construct(
        public readonly string $platform,
        public readonly array $answers,
        public readonly array $labels = [],
        public readonly array $checkboxes = [],
        public readonly ?string $formId = null,
        public readonly ?string $formName = null,
        public readonly ?string $campaignId = null,
        public readonly ?string $campaignName = null,
        public readonly ?string $adsetId = null,
        public readonly ?string $adsetName = null,
        public readonly ?string $adId = null,
        public readonly ?string $adName = null,
        public readonly ?string $gclid = null,
        public readonly ?string $network = null,       // Meta: fb | ig (o el que mande)
        public readonly bool $organic = false,
        public readonly ?CarbonImmutable $createdAt = null,
        public readonly ?string $leadUrn = null,       // LinkedIn: urn:li:leadGenFormResponse:… (para la conversión)
        public readonly bool $test = false,            // Meta: lo mandó la herramienta de pruebas (0.69.5)
    ) {}

    /**
     * El lead que devuelve la Graph API (`GET /{leadgen_id}`). Trae las claves de las preguntas y de las opciones, no su
     * texto: con `form_questions` (`MetaLeadAds::lead`, 0.75.0) se guarda la pregunta y la opción que vio la persona.
     *
     * @param  array<string, mixed>  $lead
     */
    public static function fromMeta(array $lead): self
    {
        $answers = [];
        $labels = [];
        $questions = (array) ($lead['form_questions'] ?? []);
        $test = false;
        foreach ((array) ($lead['field_data'] ?? []) as $field) {
            if (! is_array($field) || ! is_string($field['name'] ?? null)) {
                continue;
            }
            // La herramienta de pruebas de Meta llena los campos con «<test lead: dummy data for …>» (0.69.4): esos
            // valores no se guardan como nombre, correo ni teléfono, y el lead queda marcado de prueba (0.69.5).
            $values = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) ($field['values'] ?? [])), fn ($v) => $v !== ''));
            $kept = array_values(array_filter($values, fn ($v) => preg_match(self::META_TEST_VALUE, $v) !== 1));
            $test = $test || count($kept) < count($values);
            $values = $kept;
            $key = self::key($field['name']);
            $question = (array) ($questions[$key] ?? []);
            $options = (array) ($question['options'] ?? []);
            $label = is_string($question['label'] ?? null) && $question['label'] !== '' ? $question['label'] : FormAnswers::readable($field['name']);
            if ($key !== '' && $values !== [] && ! self::sensitive($key.' '.$label)) {
                $answers[$key] = mb_substr(implode(', ', array_map(fn (string $v) => (string) ($options[$v] ?? $v), $values)), 0, 1000);
                $labels[$key] = mb_substr($label, 0, 200);
            }
        }
        $checkboxes = [];
        foreach ((array) ($lead['custom_disclaimer_responses'] ?? []) as $box) {
            if (is_array($box) && is_scalar($box['checkbox_key'] ?? null)) {
                $checkboxes[self::key((string) $box['checkbox_key'])] = in_array($box['is_checked'] ?? null, [true, 1, '1', 'true'], true);
            }
        }

        return new self(
            platform: 'meta',
            answers: $answers,
            labels: $labels,
            checkboxes: $checkboxes,
            formId: self::str($lead['form_id'] ?? null),
            formName: self::str($lead['form_name'] ?? null),
            campaignId: self::str($lead['campaign_id'] ?? null),
            campaignName: self::str($lead['campaign_name'] ?? null),
            adsetId: self::str($lead['adset_id'] ?? null),
            adsetName: self::str($lead['adset_name'] ?? null),
            adId: self::str($lead['ad_id'] ?? null),
            adName: self::str($lead['ad_name'] ?? null),
            network: self::str($lead['platform'] ?? null),
            organic: in_array($lead['is_organic'] ?? false, [true, 1, '1', 'true'], true),
            createdAt: self::time($lead['created_time'] ?? null),
            test: $test,
        );
    }

    /**
     * El aviso del webhook de los formularios de clientes potenciales de Google Ads.
     * https://developers.google.com/google-ads/webhook/docs/implementation
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromGoogle(array $payload): self
    {
        $answers = [];
        $labels = [];
        foreach ((array) ($payload['user_column_data'] ?? []) as $column) {
            if (! is_array($column)) {
                continue;
            }
            $key = self::key((string) ($column['column_id'] ?? ($column['column_name'] ?? '')));
            $label = is_string($column['column_name'] ?? null) ? mb_substr($column['column_name'], 0, 200) : $key;
            $value = is_scalar($column['string_value'] ?? null) ? trim((string) $column['string_value']) : '';
            if ($key === '' || $value === '' || self::sensitive($key.' '.$label)) {
                continue;
            }
            $answers[$key] = mb_substr($value, 0, 1000);
            $labels[$key] = $label;
        }

        return new self(
            platform: 'google',
            answers: $answers,
            labels: $labels,
            formId: self::str($payload['form_id'] ?? null),
            campaignId: self::str($payload['campaign_id'] ?? null),
            adsetId: self::str($payload['adgroup_id'] ?? null),
            adId: self::str($payload['creative_id'] ?? null),
            gclid: self::str($payload['gcl_id'] ?? null),
        );
    }

    /**
     * Una respuesta de la Lead Sync API de LinkedIn (`leadFormResponses`) con su formulario ya leído
     * (LinkedInLeads::normalizeForm): cada respuesta se busca por el ID de la pregunta; las de opción múltiple llevan el
     * texto de las opciones elegidas.
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $form
     */
    public static function fromLinkedIn(array $response, array $form): self
    {
        $byId = [];
        foreach ((array) ($form['questions'] ?? []) as $q) {
            if (is_array($q) && is_scalar($q['question_id'] ?? null)) {
                $byId[(string) $q['question_id']] = $q;
            }
        }
        $answers = [];
        $labels = [];
        foreach ((array) ($response['formResponse']['answers'] ?? []) as $answer) {
            if (! is_array($answer) || ! is_scalar($answer['questionId'] ?? null)) {
                continue;
            }
            $q = $byId[(string) $answer['questionId']] ?? ['key' => 'q_'.$answer['questionId'], 'label' => null, 'options' => []];
            $details = (array) ($answer['answerDetails'] ?? $answer['accepted'] ?? []);
            $value = $details['textQuestionAnswer']['answer'] ?? null;
            if (! is_string($value) && is_array($details['multipleChoiceAnswer']['options'] ?? null)) {
                $options = (array) ($q['options'] ?? []);
                $value = implode(', ', array_map(fn ($o) => (string) ($options[(string) $o] ?? $o), array_filter($details['multipleChoiceAnswer']['options'], 'is_scalar')));
            }
            $key = self::key((string) $q['key']);
            $label = is_string($q['label'] ?? null) ? mb_substr($q['label'], 0, 200) : $key;
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($key === '' || $value === '' || self::sensitive($key.' '.$label)) {
                continue;
            }
            $answers[$key] = mb_substr($value, 0, 1000);
            $labels[$key] = $label;
        }
        $checkboxes = [];
        foreach ((array) ($response['formResponse']['consentResponses'] ?? []) as $consent) {
            if (is_array($consent) && is_scalar($consent['consentId'] ?? null)) {
                $checkboxes['consent_'.$consent['consentId']] = in_array($consent['accepted'] ?? null, [true, 1, '1', 'true'], true);
            }
        }
        $id = is_scalar($response['id'] ?? null) ? (string) $response['id'] : null;
        $campaign = $response['leadMetadata']['sponsoredLeadMetadata']['campaign'] ?? null;
        $at = $response['submittedAt'] ?? null;

        return new self(
            platform: 'linkedin',
            answers: $answers,
            labels: $labels,
            checkboxes: $checkboxes,
            formId: self::str($form['id'] ?? null) ?? (is_string($response['versionedLeadGenFormUrn'] ?? null) && preg_match('/leadGenForm:(\d+)/', $response['versionedLeadGenFormUrn'], $m) === 1 ? $m[1] : null),
            formName: self::str($form['name'] ?? null),
            campaignId: is_string($campaign) && preg_match('/(\d+)$/', $campaign, $c) === 1 ? $c[1] : null,
            campaignName: self::str($response['leadMetadataInfo']['sponsoredLeadMetadataInfo']['campaign']['name'] ?? null),
            adId: is_string($response['associatedEntity']['associatedCreative'] ?? null) && preg_match('/(\d+)$/', $response['associatedEntity']['associatedCreative'], $a) === 1 ? $a[1] : null,
            createdAt: is_numeric($at) ? CarbonImmutable::createFromTimestampMs((int) $at) : null,
            leadUrn: $id !== null ? 'urn:li:leadGenFormResponse:'.mb_substr($id, 0, 100) : null,
        );
    }

    public function email(): ?string
    {
        foreach (['email', 'work_email'] as $key) {
            if (isset($this->answers[$key]) && filter_var($this->answers[$key], FILTER_VALIDATE_EMAIL) !== false) {
                return mb_strtolower($this->answers[$key]);
            }
        }

        return null;
    }

    /** ¿El formulario trajo algo en el correo, aunque no sea un correo válido? */
    public function givenEmail(): bool
    {
        return isset($this->answers['email']) || isset($this->answers['work_email']);
    }

    public function phone(): ?string
    {
        return $this->answers['phone_number'] ?? $this->answers['phone'] ?? $this->answers['work_phone_number'] ?? $this->answers['work_phone'] ?? null;
    }

    /** @return array{0: string|null, 1: string|null} */
    public function names(): array
    {
        $first = $this->answers['first_name'] ?? null;
        $last = $this->answers['last_name'] ?? null;
        if ($first === null && isset($this->answers['full_name'])) {
            $parts = preg_split('/\s+/', trim($this->answers['full_name']), 2) ?: [''];
            $first = $parts[0] !== '' ? $parts[0] : null;
            $last = $parts[1] ?? null;
        }

        return [$first !== null ? mb_substr($first, 0, 80) : null, $last !== null ? mb_substr($last, 0, 80) : null];
    }

    /** ¿La casilla o la respuesta `$key` dice que sí? */
    public function accepted(string $key): bool
    {
        $key = self::key($key);
        if (array_key_exists($key, $this->checkboxes)) {
            return $this->checkboxes[$key];
        }
        $value = $this->answers[$key] ?? null;
        if ($value === null) {
            return false;
        }
        $norm = mb_strtolower(trim(Str::ascii($value)));

        return in_array($norm, ['1', 'true', 'yes', 'y', 'si', 's', 'acepto', 'autorizo', 'quiero'], true)
            || preg_match('/^(si|yes|acepto|autorizo|quiero)\b/', $norm) === 1;
    }

    /** Las respuestas que no son datos de contacto (para la calificación con IA y el panel). */
    public function message(): ?string
    {
        $lines = [];
        foreach ($this->answers as $key => $value) {
            if (! in_array($key, self::CONTACT_FIELDS, true)) {
                $lines[] = ($this->labels[$key] ?? str_replace('_', ' ', $key)).': '.$value;
            }
        }

        return $lines !== [] ? mb_substr(implode("\n", $lines), 0, 3000) : null;
    }

    /**
     * Sin las preguntas que el negocio eligió no guardar en este formulario (0.75.0). Los datos de contacto se quedan: sin
     * ellos no hay a quién responderle.
     *
     * @param  list<string>  $keys
     */
    public function without(array $keys): self
    {
        $keys = array_flip(array_diff($keys, self::CONTACT_FIELDS));

        return $keys === [] ? $this : new self(...['answers' => array_diff_key($this->answers, $keys), 'labels' => array_diff_key($this->labels, $keys)] + get_object_vars($this));
    }

    /** @return array<string, mixed> lo que se guarda cifrado en `lead_ad_leads.data` */
    public function toArray(): array
    {
        return array_filter([
            'answers' => $this->answers,
            'labels' => $this->labels !== [] ? $this->labels : null,
            'checkboxes' => $this->checkboxes !== [] ? $this->checkboxes : null,
            'form_name' => $this->formName,
            'campaign_name' => $this->campaignName,
            'adset_name' => $this->adsetName,
            'ad_name' => $this->adName,
            'network' => $this->network,
            'organic' => $this->organic ?: null,
            'gclid' => $this->gclid,
            'lead_urn' => $this->leadUrn,
            'created_time' => $this->createdAt?->toIso8601String(),
            'test' => $this->test ?: null,
        ], fn ($v) => $v !== null);
    }

    private static function sensitive(string $text): bool
    {
        return preg_match(self::SENSITIVE, str_replace('_', ' ', $text)) === 1;
    }

    public static function key(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/[^a-z0-9_]+/', '_', mb_strtolower(trim($name))), '_'), 0, 80);
    }

    private static function str(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 200) : null;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        try {
            return is_int($value) ? CarbonImmutable::createFromTimestamp($value) : CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
