<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\LinkedInProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Leads de los formularios de anuncios de LinkedIn (Lead Gen Forms, 0.66.0) con la Lead Sync API, para la cuenta
 * publicitaria elegida en la conexión. Entran por el mismo camino que los de Meta y Google (ReceiveAdLead →
 * ProcessAdLead → ImportAdLead), idempotentes por el ID de la respuesta.
 *
 * - **Revisión cada 10 minutos** (lo principal): `GET /rest/leadFormResponses?q=owner` con los enviados desde el
 *   cursor (`settings.cursor_ms`, con 10 minutos de margen para lo que LinkedIn publique tarde) hasta ahora. La primera
 *   vez trae los últimos `BACKFILL_DAYS` días. https://learn.microsoft.com/linkedin/marketing/lead-sync/leadsync
 * - **Aviso al momento** (además): la suscripción `POST /rest/leadNotifications` con la URL del webhook de la
 *   plataforma. En Lead Sync se crea solo por la API, no en la pestaña «Webhooks» del portal; LinkedIn valida la URL con
 *   un GET `challengeCode` (responder en menos de 3 s) y lo repite cada 2 horas, y desde el 16 de marzo de 2026 solo
 *   avisa a las URL validadas (https://learn.microsoft.com/linkedin/shared/api-guide/webhook-validation). Si no se
 *   puede, queda solo la revisión y se dice en palabras.
 *
 * Las respuestas solo traen el ID de cada pregunta: el formulario (`GET /rest/leadForms/{id}`, guardado un día en
 * caché) dice cuál es el correo, el teléfono, el nombre y las casillas de consentimiento.
 */
class LinkedInLeads
{
    /** Días hacia atrás que se traen al prender la cuenta. */
    public const BACKFILL_DAYS = 7;

    /** Margen del cursor: LinkedIn puede publicar una respuesta unos minutos después de `submittedAt`. */
    private const OVERLAP_MS = 600_000;

    /** Respuestas por página (máximo de Rest.li en esta API [verificar]). */
    private const PAGE_SIZE = 100;

    /** Páginas por revisión: lo que no alcance sigue en la próxima. */
    private const MAX_PAGES = 20;

    public function __construct(private readonly LinkedInApi $api, private readonly ReceiveAdLead $receive) {}

    /** La conexión de LinkedIn del espacio de trabajo activo, o null. */
    public static function connection(): ?OAuthConnection
    {
        return OAuthConnection::query()->where('provider', ConnectionProvider::LinkedIn->value)->where('subject', '')
            ->where('status', '!=', OAuthConnection::REVOKED)->orderByDesc('updated_at')->first();
    }

    /** ¿La conexión tiene el permiso de Lead Sync? */
    public static function canRead(OAuthConnection $connection): bool
    {
        return array_diff(LinkedInProvider::scopesFor('leads'), $connection->scopes ?? []) === [];
    }

    /**
     * Empieza a recibir los leads de la cuenta publicitaria: crea (o vuelve a prender) la fuente, intenta suscribir el
     * webhook y deja la primera revisión en la cola.
     *
     * @throws ConnectionError
     */
    public function enable(OAuthConnection $connection, string $adAccountUrn): LeadAdSource
    {
        $id = LinkedInApi::idOf($adAccountUrn) ?? throw new ConnectionError(__('Elige una cuenta publicitaria de LinkedIn.'), 'asset');
        $account = collect((array) ($connection->asset('linkedin')['ad_accounts'] ?? []))->first(fn ($a) => is_array($a) && ($a['urn'] ?? null) === $adAccountUrn);
        if (! is_array($account)) {
            throw new ConnectionError(__('Esa cuenta publicitaria no está entre las que autorizaste en LinkedIn.'), 'asset');
        }
        // Como las páginas de Meta: una cuenta publicitaria recibe sus leads en un solo espacio de trabajo; si no, cada
        // aviso del webhook se copiaba también en el negocio de otra persona (0.67.0, auditoría D7.5).
        $taken = LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::LINKEDIN)->where('external_id', $id)
            ->where('status', '!=', 'disabled')->where('workspace_id', '!=', $connection->workspace_id)->exists();
        if ($taken) {
            throw new ConnectionError(__('Esa cuenta publicitaria ya recibe sus leads en otro espacio de trabajo.'), 'asset');
        }
        $source = LeadAdSource::query()->where('platform', LeadAdSource::LINKEDIN)->where('external_id', $id)->first() ?? new LeadAdSource([
            'workspace_id' => $connection->workspace_id, 'platform' => LeadAdSource::LINKEDIN, 'external_id' => $id,
            'token' => 'lin_'.Str::random(32),
        ]);
        $settings = (array) ($source->settings ?? []);
        $settings['cursor_ms'] ??= CarbonImmutable::now()->subDays(self::BACKFILL_DAYS)->getTimestampMs();
        $source->forceFill([
            'name' => mb_substr((string) ($account['name'] ?? $id), 0, 160),
            'oauth_connection_id' => $connection->id,
            'status' => 'active',
            'last_error' => null,
            'settings' => $settings,
        ])->save();
        $this->subscribe($source, $connection);
        SyncLinkedInLeads::dispatch($source->workspace_id, $source->id);

        return $source;
    }

    /** Deja de recibir: borra la suscripción del webhook (lo mejor posible) y apaga la fuente. */
    public function disable(LeadAdSource $source): void
    {
        $this->unsubscribe($source);
        $source->forceFill(['status' => 'disabled'])->save();
    }

    /**
     * La conexión de LinkedIn se va a desconectar (antes de borrar sus tokens): cada cuenta que la usa suelta su
     * webhook y queda en error con el aviso, para retomarla sola al volver a conectar (`reattach`).
     */
    public function detach(OAuthConnection $connection, string $notice): void
    {
        foreach (LeadAdSource::query()->where('platform', LeadAdSource::LINKEDIN)->where('oauth_connection_id', $connection->id)->where('status', '!=', 'disabled')->get() as $source) {
            $this->unsubscribe($source, $connection);
            $source->forceFill(['status' => 'error', 'last_error' => mb_substr($notice, 0, 500)])->save();
        }
    }

    /** Se volvió a conectar LinkedIn: las cuentas que esperaban la conexión vuelven a revisarse. */
    public function reattach(OAuthConnection $connection): void
    {
        foreach (LeadAdSource::query()->where('platform', LeadAdSource::LINKEDIN)->where('oauth_connection_id', $connection->id)->where('status', 'error')->get() as $source) {
            $settings = (array) ($source->settings ?? []);
            unset($settings['sync_error']);
            $source->forceFill(['status' => 'active', 'last_error' => null, 'settings' => $settings])->save();
            if (self::canRead($connection)) {
                $this->subscribe($source, $connection);
                SyncLinkedInLeads::dispatch($source->workspace_id, $source->id);
            }
        }
    }

    private function unsubscribe(LeadAdSource $source, ?OAuthConnection $connection = null): void
    {
        $connection ??= $source->oauth_connection_id !== null ? OAuthConnection::query()->where('workspace_id', $source->workspace_id)->find($source->oauth_connection_id) : null;
        $subscription = (string) (($source->settings ?? [])['webhook']['id'] ?? '');
        if ($connection !== null && $connection->isActive() && $subscription !== '') {
            try {
                $this->api->delete($connection, 'leadNotifications/'.rawurlencode($subscription));
            } catch (ConnectionError $e) {
                Log::notice('igr.capture.linkedin_unsubscribe_failed', ['source' => $source->id, 'reason' => $e->reason]);
            }
        }
        $settings = (array) ($source->settings ?? []);
        unset($settings['webhook']);
        $source->forceFill(['settings' => $settings])->save();
    }

    /**
     * Trae los leads nuevos desde el cursor y los deja en la cola. Devuelve cuántos son nuevos.
     *
     * @throws ConnectionError si LinkedIn falla (la fuente queda con el motivo en palabras)
     */
    public function sync(LeadAdSource $source): int
    {
        $connection = $source->oauth_connection_id !== null ? OAuthConnection::query()->where('workspace_id', $source->workspace_id)->find($source->oauth_connection_id) : null;
        if ($connection === null || ! $connection->isActive()) {
            $this->fail($source, __('La conexión con LinkedIn se cerró o venció. Vuelve a conectarla en Conexiones.'), true);

            return 0;
        }
        if (! self::canRead($connection)) {
            $this->fail($source, __('A la app de LinkedIn le falta el producto Lead Sync API. Cuando LinkedIn lo apruebe, vuelve a conectar LinkedIn en Conexiones.'), true);

            return 0;
        }
        $settings = (array) ($source->settings ?? []);
        $now = CarbonImmutable::now()->getTimestampMs();
        $from = max(0, (int) ($settings['cursor_ms'] ?? CarbonImmutable::now()->subDays(self::BACKFILL_DAYS)->getTimestampMs()) - self::OVERLAP_MS);
        $owner = '(sponsoredAccount:'.LinkedInApi::urn('urn:li:sponsoredAccount:'.$source->external_id).')';
        $new = 0;
        $latest = null;
        $complete = false;
        try {
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $response = $this->api->get($connection, 'leadFormResponses', [
                    'q' => 'owner',
                    'owner' => $owner,
                    'leadType' => '(leadType:SPONSORED)',
                    'limitedToTestLeads' => 'false',
                    'submittedAtTimeRange' => '(start:'.$from.',end:'.$now.')',
                    'count' => self::PAGE_SIZE,
                    'start' => $page * self::PAGE_SIZE,
                ]);
                if (! $response->successful()) {
                    throw new ConnectionError(LinkedInApi::message($response), 'provider', LinkedInApi::isPermissionError($response));
                }
                $elements = array_values(array_filter((array) $response->json('elements', []), 'is_array'));
                foreach ($elements as $element) {
                    $new += $this->receive($source, $element) ? 1 : 0;
                    $at = (int) ($element['submittedAt'] ?? 0);
                    $latest = max($latest ?? 0, $at);
                }
                $total = (int) ($response->json('paging.total') ?? 0);
                if (count($elements) < self::PAGE_SIZE || ($total > 0 && ($page + 1) * self::PAGE_SIZE >= $total)) {
                    $complete = true;
                    break;
                }
            }
        } catch (ConnectionError $e) {
            $this->fail($source, $e->getMessage(), $e->permanent);
            throw $e;
        }
        // Con todo leído, el cursor llega a ahora; si quedaron páginas, hasta el último enviado que se alcanzó a leer.
        $settings['cursor_ms'] = $complete ? $now : max((int) ($settings['cursor_ms'] ?? 0), (int) $latest);
        $settings['last_sync_at'] = CarbonImmutable::now()->toIso8601String();
        $settings['last_sync_new'] = $new;
        unset($settings['sync_error']);
        $source->forceFill(['settings' => $settings, 'status' => 'active', 'last_error' => null])->save();

        return $new;
    }

    /**
     * Una respuesta que llegó por la revisión o el webhook: queda en `lead_ad_leads` (cifrada) y en la cola.
     *
     * @param  array<string, mixed>  $element
     */
    public function receive(LeadAdSource $source, array $element, bool $fetched = true): bool
    {
        $id = is_scalar($element['id'] ?? null) ? trim((string) $element['id']) : '';
        if ($id === '') {
            return false;
        }
        $at = is_numeric($element['submittedAt'] ?? null) ? CarbonImmutable::createFromTimestampMs((int) $element['submittedAt']) : null;
        $row = $this->receive->handle($source, $id, [
            'form_id' => self::formId($element['versionedLeadGenFormUrn'] ?? $element['leadGenForm'] ?? null),
            'campaign_id' => LinkedInApi::idOf($element['leadMetadata']['sponsoredLeadMetadata']['campaign'] ?? null),
            'ad_id' => LinkedInApi::idOf($element['associatedEntity']['associatedCreative'] ?? null),
        ], $fetched ? ['response' => $element] : [], (bool) ($element['testLead'] ?? false), $at);

        return $row !== null;
    }

    /**
     * Una respuesta por su ID (para el aviso del webhook, que solo trae la URN).
     *
     * @return array<string, mixed>
     *
     * @throws ConnectionError
     */
    public function response(LeadAdSource $source, string $responseId): array
    {
        $response = $this->api->get($this->connectionOf($source), 'leadFormResponses/'.rawurlencode($responseId));
        if (! $response->successful()) {
            throw self::error($response);
        }

        return (array) $response->json();
    }

    /**
     * Los formularios de la cuenta con sus preguntas y casillas de consentimiento, en la forma de los de Meta.
     *
     * @return list<array{id: string, name: string, status: string|null, questions: list<array{key: string, label: string, type: string|null, question_id: string, field: string|null, options: array<string, string>}>, checkboxes: list<array{key: string, text: string, required: bool, checked_by_default: bool, consent_id: string}>}>
     *
     * @throws ConnectionError
     */
    public function forms(LeadAdSource $source): array
    {
        $response = $this->api->get($this->connectionOf($source), 'leadForms', [
            'q' => 'owner', 'owner' => '(sponsoredAccount:'.LinkedInApi::urn('urn:li:sponsoredAccount:'.$source->external_id).')', 'count' => 100,
        ]);
        if (! $response->successful()) {
            throw new ConnectionError(LinkedInApi::message($response), 'provider');
        }
        $out = [];
        foreach ((array) $response->json('elements', []) as $raw) {
            if (is_array($raw)) {
                $form = self::normalizeForm($raw);
                if ($form['id'] !== '') {
                    Cache::put(self::formKey($source, $form['id']), $raw, now()->addDay());
                    $out[] = $form;
                }
            }
        }

        return $out;
    }

    /**
     * Un formulario (de la caché de un día o de LinkedIn).
     *
     * @return array{id: string, name: string, status: string|null, questions: list<array{key: string, label: string, type: string|null, question_id: string, field: string|null, options: array<string, string>}>, checkboxes: list<array{key: string, text: string, required: bool, checked_by_default: bool, consent_id: string}>}
     *
     * @throws ConnectionError
     */
    public function form(LeadAdSource $source, string $formId): array
    {
        // Se guarda lo que devolvió LinkedIn y se normaliza al leerlo: la forma es siempre la de normalizeForm().
        $cached = Cache::get(self::formKey($source, $formId));
        if (is_array($cached) && $cached !== []) {
            return self::normalizeForm($cached);
        }
        $response = $this->api->get($this->connectionOf($source), 'leadForms/'.rawurlencode($formId));
        if (! $response->successful()) {
            throw self::error($response);
        }
        $raw = (array) $response->json();
        Cache::put(self::formKey($source, $formId), $raw, now()->addDay());
        $form = self::normalizeForm($raw);

        return $form;
    }

    /**
     * El formulario de LinkedIn en la forma de la plataforma: cada pregunta con su clave (`first_name`, `email`… para
     * las estándar y `AdLeadData::key` del nombre para las propias), su texto, el ID de LinkedIn y las opciones; cada
     * casilla de consentimiento como `consent_{id}`.
     *
     * @param  array<string, mixed>  $raw
     * @return array{id: string, name: string, status: string|null, questions: list<array{key: string, label: string, type: string|null, question_id: string, field: string|null, options: array<string, string>}>, checkboxes: list<array{key: string, text: string, required: bool, checked_by_default: bool, consent_id: string}>}
     */
    public static function normalizeForm(array $raw): array
    {
        $questions = [];
        foreach ((array) ($raw['content']['questions'] ?? []) as $q) {
            if (! is_array($q) || ! is_scalar($q['questionId'] ?? null)) {
                continue;
            }
            $qid = (string) $q['questionId'];
            $label = self::localized($q['question'] ?? null) ?? (is_string($q['name'] ?? null) ? $q['name'] : $qid);
            $field = is_string($q['predefinedField'] ?? null) ? $q['predefinedField'] : null;
            $key = $field !== null ? (AdLeadData::LINKEDIN_FIELDS[$field] ?? AdLeadData::key($field)) : (AdLeadData::key(is_string($q['name'] ?? null) ? $q['name'] : $label) ?: 'q_'.$qid);
            $options = [];
            foreach ((array) ($q['questionDetails']['multipleChoiceQuestionDetails']['options'] ?? []) as $o) {
                if (is_array($o) && is_scalar($o['id'] ?? null)) {
                    $options[(string) $o['id']] = self::localized($o['text'] ?? null) ?? (string) $o['id'];
                }
            }
            $questions[] = ['key' => $key, 'label' => mb_substr($label, 0, 300), 'type' => $field ?? ($options !== [] ? 'MULTIPLE_CHOICE' : 'TEXT'), 'question_id' => $qid, 'field' => $field, 'options' => $options];
        }
        $boxes = [];
        foreach ((array) ($raw['content']['legalInfo']['consents'] ?? []) as $c) {
            if (is_array($c) && is_scalar($c['id'] ?? null)) {
                $boxes[] = ['key' => 'consent_'.$c['id'], 'text' => mb_substr(self::localized($c['consent'] ?? null) ?? '', 0, 600), 'required' => (bool) ($c['checkRequired'] ?? false),
                    'checked_by_default' => false, 'consent_id' => (string) $c['id']];
            }
        }

        return [
            'id' => is_scalar($raw['id'] ?? null) ? (string) $raw['id'] : '',
            'name' => is_string($raw['name'] ?? null) && $raw['name'] !== '' ? mb_substr($raw['name'], 0, 200) : (string) ($raw['id'] ?? ''),
            'status' => is_string($raw['state'] ?? null) ? $raw['state'] : null,
            'questions' => $questions,
            'checkboxes' => $boxes,
        ];
    }

    /**
     * El error de leer una respuesta o un formulario. Un 404 es `not_found`: no existe (o no es de la cuenta) y solo
     * falla esa fila, nunca apaga la fuente (`ProcessAdLead`); un 403, o un 401 que no es del token, sí es de permisos
     * o de rol (0.67.0, auditoría C1; 0.69.7).
     */
    private static function error(Response $response): ConnectionError
    {
        return $response->status() === 404
            ? new ConnectionError(LinkedInApi::message($response), 'not_found', true)
            : new ConnectionError(LinkedInApi::message($response), 'provider', LinkedInApi::isPermissionError($response));
    }

    /** El ID del formulario de `urn:li:versionedLeadGenForm:(urn:li:leadGenForm:3162,1)` o `urn:li:leadGenForm:3162`. */
    public static function formId(mixed $urn): ?string
    {
        return is_string($urn) && preg_match('/leadGenForm:(\d{1,30})/', $urn, $m) === 1 ? $m[1] : null;
    }

    /** El texto de un MultiLocaleString de LinkedIn (`{localized: {es_ES: …}, preferredLocale}`): español si hay. */
    public static function localized(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value !== '' ? $value : null;
        }
        $localized = is_array($value) ? (array) ($value['localized'] ?? []) : [];
        if ($localized === []) {
            return null;
        }
        foreach ($localized as $locale => $text) {
            if (str_starts_with((string) $locale, 'es') && is_string($text) && $text !== '') {
                return $text;
            }
        }
        $first = reset($localized);

        return is_string($first) && $first !== '' ? $first : null;
    }

    /** La suscripción al webhook de Lead Sync (lo mejor posible: si LinkedIn no la acepta, queda la revisión). */
    private function subscribe(LeadAdSource $source, OAuthConnection $connection): void
    {
        $settings = (array) ($source->settings ?? []);
        if (! (bool) config('igr-capture.linkedin.webhook', true) || is_string($settings['webhook']['id'] ?? null)) {
            return;
        }
        try {
            $response = $this->api->post($connection, 'leadNotifications', [
                'webhook' => self::webhookUrl(),
                'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:'.$source->external_id],
                'leadType' => 'SPONSORED',
            ]);
            $id = $response->header('x-restli-id') ?: (is_scalar($response->json('id')) ? (string) $response->json('id') : '');
            $settings['webhook'] = $response->successful() && $id !== ''
                ? ['id' => mb_substr($id, 0, 100), 'status' => 'active', 'at' => now()->toIso8601String()]
                : ['status' => 'off', 'error' => mb_substr(LinkedInApi::message($response), 0, 300)];
        } catch (ConnectionError $e) {
            $settings['webhook'] = ['status' => 'off', 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
        $source->forceFill(['settings' => $settings])->save();
    }

    public static function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/webhooks/linkedin/leads';
    }

    private function fail(LeadAdSource $source, string $message, bool $permanent): void
    {
        $settings = (array) ($source->settings ?? []);
        $settings['sync_error'] = mb_substr($message, 0, 500);
        $settings['last_sync_at'] = CarbonImmutable::now()->toIso8601String();
        $source->forceFill(array_filter([
            'settings' => $settings,
            'status' => $permanent ? 'error' : null,
            'last_error' => $permanent ? mb_substr($message, 0, 500) : null,
        ], fn ($v) => $v !== null))->save();
        Log::warning('igr.capture.linkedin_sync_failed', ['workspace' => $source->workspace_id, 'source' => $source->id, 'permanent' => $permanent]);
    }

    private function connectionOf(LeadAdSource $source): OAuthConnection
    {
        $connection = $source->oauth_connection_id !== null ? OAuthConnection::query()->where('workspace_id', $source->workspace_id)->find($source->oauth_connection_id) : null;
        if ($connection === null || ! $connection->isActive()) {
            throw ConnectionError::reconnect('LinkedIn');
        }

        return $connection;
    }

    private static function formKey(LeadAdSource $source, string $formId): string
    {
        return RedisKey::for($source->workspace_id, 'linkedin-form:'.$source->id.':'.$formId);
    }
}
