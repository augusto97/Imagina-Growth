<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\MetaProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Messaging\Support\MetaPageSubscription;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meta Lead Ads con la conexión de Meta del espacio de trabajo (Login for Business, hub/CLAUDE.md §19) y el mismo
 * cliente HTTP y versión de la Graph API que las conexiones (`MetaProvider`):
 *
 * - Suscribir la página (`POST /{página}/subscribed_apps`) con la lista completa de `MetaPageSubscription` (`leadgen`,
 *   `feed` y los de Messenger) unida a lo que ya tenía. Desconectar la página en la plataforma no le quita `leadgen` en
 *   Meta (0.69.4): Messenger la volvería a pedir; los avisos de una página apagada se ignoran con su motivo en el log.
 * - Los formularios de la página (`GET /{página}/leadgen_forms`) con sus preguntas y casillas, para elegir cuál es el
 *   consentimiento de cada canal.
 * - Leer un lead (`GET /{leadgen_id}`) con el token de la página. El lead no trae el nombre del formulario, solo su ID:
 *   `lead()` le suma `form_name` (el de los ajustes del formulario, o `GET /{form_id}?fields=name` guardado
 *   `FORM_NAME_DAYS` en la caché, 0.44.1), para que «Últimos leads de anuncios» y el origen del lead digan su nombre.
 *
 * Los permisos que hacen falta (`igr-capture.meta_lead_scopes`) se revisan contra los que entregó Meta al conectar; si
 * faltan, el estado lo dice en palabras. https://developers.facebook.com/docs/marketing-api/guides/lead-ads [verificar]
 */
final class MetaLeadAds
{
    public const LEAD_FIELDS = 'id,created_time,field_data,custom_disclaimer_responses,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,is_organic,platform';

    /** Sin los nombres de la campaña, el conjunto y el anuncio (0.69.4): si el token no puede leer los anuncios. */
    public const LEAD_FIELDS_MIN = 'id,created_time,field_data,custom_disclaimer_responses,form_id,ad_id,adset_id,campaign_id,is_organic,platform';

    /** Días que se guarda el nombre de un formulario de Meta (cambia poco; se renueva al listar los formularios). */
    public const FORM_NAME_DAYS = 7;

    /**
     * Códigos de Meta que pasan solos y se reintentan con espera (0.69.9): 1 y 2 (falla pasajera), 4 (límite de la app),
     * 17 (del usuario), 32 (de la página), 341 (de la app), 613 (de llamadas), 80001 (de la página) y 80005 (de LeadGen).
     * Meta los responde con 4xx; antes contaban como un problema de permisos: la página quedaba en error con «vuelve a
     * conectar» y el lead no se volvía a pedir. https://developers.facebook.com/docs/graph-api/overview/rate-limiting
     */
    public const TRANSIENT_CODES = [1, 2, 4, 17, 32, 341, 613, 80001, 80005];

    /** Páginas de 100 que se leen como mucho de una lista (0.80.0). */
    public const LIST_PAGES = 50;

    public function __construct(private readonly MetaProvider $meta = new MetaProvider) {}

    /** La conexión de Meta (Login for Business) del espacio de trabajo activo, si existe. */
    public static function connection(): ?OAuthConnection
    {
        return OAuthConnection::query()->where('provider', ConnectionProvider::Meta->value)->where('subject', '')
            ->orderByRaw("status = 'active' DESC")->first();
    }

    /**
     * Los permisos que le faltan a la conexión para Lead Ads, con su nombre en palabras.
     *
     * @return list<array{scope: string, label: string}>
     */
    public static function missingScopes(OAuthConnection $connection): array
    {
        $out = [];
        foreach ((array) config('igr-capture.meta_lead_scopes') as $scope) {
            if (! $connection->hasScope((string) $scope)) {
                $out[] = ['scope' => (string) $scope, 'label' => self::scopeLabel((string) $scope)];
            }
        }

        return $out;
    }

    public static function scopeLabel(string $scope): string
    {
        return match ($scope) {
            'leads_retrieval' => __('leer los clientes potenciales de tus formularios'),
            'pages_manage_metadata' => __('recibir los avisos de tu página'),
            'pages_show_list' => __('ver tus páginas'),
            'pages_read_engagement' => __('leer la información de tu página'),
            'pages_manage_ads' => __('administrar los anuncios de tu página'),
            'ads_management' => __('leer los anuncios de los que llegan tus clientes potenciales'),
            default => $scope,
        };
    }

    /**
     * Suscribe la página con la lista completa de `MetaPageSubscription` (también los campos de Messenger y `feed`, unida
     * a lo que ya tenía: Meta reemplaza la lista en cada POST). Devuelve el error en palabras o null si `leadgen` quedó.
     */
    public function subscribe(string $pageId, string $pageToken): ?string
    {
        $result = MetaPageSubscription::ensure($pageId, $pageToken);
        if (in_array('leadgen', $result['fields'], true) && $result['ok']) {
            return null;
        }

        return $result['error'] ?? __('Meta no suscribió la página a los clientes potenciales.');
    }

    /**
     * Los formularios de la página con sus preguntas y casillas (las que vienen marcadas por defecto no sirven como
     * consentimiento).
     *
     * @return list<array{id: string, name: string, status: string|null, questions: list<array{key: string, label: string, type: string|null}>, checkboxes: list<array{key: string, text: string, required: bool, checked_by_default: bool}>}>
     *
     * @throws ConnectionError
     */
    public function forms(LeadAdSource $source): array
    {
        $response = $this->meta->get((string) $source->external_id.'/leadgen_forms', [
            'fields' => 'id,name,status,questions{key,label,type},legal_content{custom_disclaimer{checkboxes{key,text,is_required,is_checked_by_default}}}',
            'limit' => 100,
        ], (string) $source->secret);
        if (! $response->successful()) {
            throw new ConnectionError(self::explain($response), 'provider');
        }
        $out = [];
        foreach ((array) $response->json('data', []) as $form) {
            if (! is_array($form) || ! is_scalar($form['id'] ?? null)) {
                continue;
            }
            $questions = [];
            foreach ((array) ($form['questions'] ?? []) as $q) {
                if (is_array($q) && is_string($q['key'] ?? null)) {
                    $questions[] = ['key' => AdLeadData::key($q['key']), 'label' => (string) ($q['label'] ?? $q['key']), 'type' => isset($q['type']) ? (string) $q['type'] : null];
                }
            }
            $boxes = [];
            foreach ((array) ($form['legal_content']['custom_disclaimer']['checkboxes'] ?? []) as $box) {
                if (is_array($box) && is_scalar($box['key'] ?? null)) {
                    $boxes[] = ['key' => AdLeadData::key((string) $box['key']), 'text' => (string) ($box['text'] ?? ''), 'required' => (bool) ($box['is_required'] ?? false),
                        'checked_by_default' => (bool) ($box['is_checked_by_default'] ?? false)];
                }
            }
            if (is_string($form['name'] ?? null) && $form['name'] !== '') {
                self::rememberFormName($source, (string) $form['id'], $form['name']);
            }
            $out[] = ['id' => (string) $form['id'], 'name' => (string) ($form['name'] ?? $form['id']), 'status' => isset($form['status']) ? (string) $form['status'] : null,
                'questions' => $questions, 'checkboxes' => $boxes];
        }

        return $out;
    }

    /**
     * El lead completo. Devuelve los datos o lanza el error en palabras (`permanent` si es de permisos o del token: no
     * sirve reintentar hasta que se vuelva a conectar).
     *
     * Desde la 0.69.4 prueba primero con el token de la página y, si Meta no deja (permisos o token vencido), con el de
     * la conexión de Meta del espacio de trabajo (el usuario del sistema que tiene `leads_retrieval`). Con cada token pide
     * los nombres de la campaña, el conjunto y el anuncio y, si Meta no deja leerlos, solo los IDs (`LEAD_FIELDS_MIN`).
     * Cada rechazo queda en el log `igr.capture.meta_lead_read_failed` con el código de Meta (sin datos del lead).
     * Debe correr dentro del contexto del espacio de trabajo.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectionError
     */
    public function lead(LeadAdSource $source, string $leadgenId): array
    {
        $failures = [];
        foreach ($this->leadTokens($source) as $kind => $token) {
            foreach ([self::LEAD_FIELDS, self::LEAD_FIELDS_MIN] as $fields) {
                $response = $this->meta->get($leadgenId, ['fields' => $fields], $token);
                if ($response->successful()) {
                    return $this->withForm($source, (array) $response->json());
                }
                $failures[] = ['token' => $kind, 'response' => $response];
                Log::warning('igr.capture.meta_lead_read_failed', ['source' => $source->id, 'token' => $kind, 'fields' => $fields === self::LEAD_FIELDS ? 'full' : 'min',
                    'status' => $response->status(), 'code' => $response->json('error.code'), 'subcode' => $response->json('error.error_subcode'),
                    'message' => Pii::scrub(mb_substr((string) $response->json('error.message'), 0, 300))]);
                if (! self::permanent($response)) {
                    // Pasajero (un límite de Meta o una falla suya): otro token no cambia nada; la cola reintenta con espera.
                    throw new ConnectionError(self::explainLead([['token' => $kind, 'response' => $response]]), self::transient($response) ? 'throttled' : 'provider');
                }
            }
        }
        if ($failures === []) {
            throw new ConnectionError(__('La página no tiene un acceso guardado. Vuelve a conectarla en Leads de anuncios.'), 'scopes', true);
        }

        throw new ConnectionError(self::explainLead($failures), 'scopes', true);
    }

    /**
     * Los leads de un formulario entre dos fechas (0.80.0), solo con sus IDs: cada uno se lee después con `lead()`.
     * `GET /{formulario}/leads` con `filtering` por `time_created` y paginado:
     * https://developers.facebook.com/docs/marketing-api/guides/lead-ads/retrieving
     *
     * @return array{leads: list<array{id: string, at: CarbonImmutable, ad_id: string|null, adset_id: string|null, campaign_id: string|null}>, complete: bool}
     *
     * @throws ConnectionError
     */
    public function leadsBetween(LeadAdSource $source, string $formId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$rows, $complete] = $this->listed($source, $formId.'/leads', [
            'fields' => 'id,created_time,ad_id,adset_id,campaign_id',
            'filtering' => (string) json_encode([
                ['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $from->getTimestamp()],
                ['field' => 'time_created', 'operator' => 'LESS_THAN', 'value' => $to->getTimestamp()],
            ]),
        ]);
        $leads = [];
        foreach ($rows as $row) {
            $id = is_scalar($row['id'] ?? null) ? (string) $row['id'] : '';
            try {
                $at = CarbonImmutable::parse((string) ($row['created_time'] ?? ''));
            } catch (Throwable) {
                continue;
            }
            // Se comprueba también aquí: la fecha es lo que separa a uno que llega ahora de uno que faltaba.
            if (preg_match('/^\d{1,40}$/', $id) === 1 && ($row['created_time'] ?? '') !== '' && $at->betweenIncluded($from, $to)) {
                $str = fn (string $k): ?string => is_scalar($row[$k] ?? null) ? (string) $row[$k] : null;
                $leads[] = ['id' => $id, 'at' => $at, 'ad_id' => $str('ad_id'), 'adset_id' => $str('adset_id'), 'campaign_id' => $str('campaign_id')];
            }
        }

        return ['leads' => $leads, 'complete' => $complete];
    }

    /**
     * Los IDs de los formularios de la página (0.80.0).
     *
     * @return list<string>
     *
     * @throws ConnectionError
     */
    public function formIds(LeadAdSource $source): array
    {
        [$rows] = $this->listed($source, $source->external_id.'/leadgen_forms', ['fields' => 'id']);

        return array_values(array_filter(array_map(fn (array $f): string => is_scalar($f['id'] ?? null) ? (string) $f['id'] : '', $rows), fn (string $id): bool => preg_match('/^\d{1,40}$/', $id) === 1));
    }

    /**
     * Una lista de Meta con todas sus páginas (hasta `LIST_PAGES`), con el token de la página o, si Meta no deja, con el de
     * la conexión. `permanent` solo si es de permisos o del token; `not_found` si el formulario ya no existe.
     *
     * @param  array<string, string>  $query
     * @return array{0: list<array<string, mixed>>, 1: bool} las filas y si vino completa
     *
     * @throws ConnectionError
     */
    private function listed(LeadAdSource $source, string $path, array $query): array
    {
        $first = null;
        foreach ($this->leadTokens($source) as $token) {
            $rows = [];
            $after = null;
            for ($page = 0; $page < self::LIST_PAGES; $page++) {
                $response = $this->meta->get($path, $query + ['limit' => 100] + ($after !== null ? ['after' => $after] : []), $token);
                if (self::transient($response)) {
                    throw new ConnectionError(__('Meta limitó por un rato las consultas de esta página o tuvo una falla pasajera. Vuelve a intentarlo más tarde.'), 'throttled');
                }
                if (! $response->successful()) {
                    $first ??= $response;

                    continue 2;
                }
                array_push($rows, ...array_values(array_filter((array) $response->json('data', []), 'is_array')));
                $after = $response->json('paging.cursors.after');
                if (! is_string($response->json('paging.next')) || ! is_string($after)) {
                    return [$rows, true];
                }
            }

            return [$rows, false];
        }
        if ($first === null) {
            throw new ConnectionError(__('La página no tiene un acceso guardado. Vuelve a conectarla en Leads de anuncios.'), 'scopes', true);
        }
        $denied = in_array((int) $first->json('error.code'), [3, 10, 190, 200], true) || in_array($first->status(), [401, 403], true);

        throw new ConnectionError(self::explain($first), $denied ? 'scopes' : 'not_found', $denied);
    }

    /**
     * Por qué no se pudo leer el lead, en palabras y con lo que respondió Meta (0.69.5): el mensaje, el código y el
     * subcódigo de cada acceso que se probó (sin repetir), para el lead, la página y el registro de actividad. Cabe en
     * las 500 letras de `lead_ad_leads.error`.
     *
     * @param  non-empty-list<array{token: string, response: Response}>  $failures
     */
    public static function explainLead(array $failures): string
    {
        $first = $failures[0]['response'];
        $code = (int) $first->json('error.code');
        $reason = match (true) {
            self::transient($first) => __('Meta limitó por un rato las consultas de clientes potenciales de esta página (o tuvo una falla pasajera). El lead se vuelve a pedir solo en unos minutos; no hace falta reconectar nada.'),
            in_array($code, [190, 10, 200, 3], true) || $first->status() === 403 => self::explain($first),
            $code === 100 => __('Meta no encuentra el lead o no deja leerlo con este acceso: falta el permiso leads_retrieval, la app no tiene acceso a los leads de la página (Configuración del negocio → Integraciones → Acceso a clientes potenciales) o el lead se borró.'),
            default => __('Meta no dejó leer el lead.'),
        };
        $groups = [];
        foreach ($failures as $failure) {
            $key = self::metaDetail($failure['response'], 160);
            $groups[$key] ??= ['response' => $failure['response'], 'tokens' => []];
            $groups[$key]['tokens'][$failure['token']] = true;
        }
        $said = [];
        foreach ($groups as $group) {
            $tokens = $group['tokens'];
            $who = count($tokens) > 1 ? __('con los dos accesos') : (isset($tokens['page']) ? __('con el acceso de la página') : __('con el acceso de la conexión de Meta'));
            $said[] = $who.': '.self::metaDetail($group['response'], count($groups) > 1 ? 70 : 160); // dos respuestas distintas también caben
        }

        return mb_substr($reason.' '.__('Meta respondió (:said).', ['said' => implode('; ', $said)]), 0, 500);
    }

    /** Lo que respondió Meta, sin datos personales y hasta `$max` letras: «Unsupported get request…» (código 100, subcódigo 33). */
    private static function metaDetail(Response $response, int $max): string
    {
        $message = Pii::scrub(MetaProvider::errorMessage($response));
        $message = mb_strlen($message) > $max ? mb_substr($message, 0, $max - 1).'…' : $message;
        $code = $response->json('error.code');
        $sub = $response->json('error.error_subcode');
        $codes = array_filter([
            is_scalar($code) ? __('código :code', ['code' => $code]) : __('HTTP :status', ['status' => $response->status()]),
            is_scalar($sub) ? __('subcódigo :code', ['code' => $sub]) : null,
        ]);

        return '«'.$message.'» ('.implode(', ', $codes).')';
    }

    /**
     * Los tokens con los que se puede leer un lead: el de la página y el de la conexión de Meta (si es otro).
     *
     * @return array<string, string>
     */
    private function leadTokens(LeadAdSource $source): array
    {
        $tokens = [];
        if (is_string($source->secret) && $source->secret !== '') {
            $tokens['page'] = $source->secret;
        }
        $connection = ($source->oauth_connection_id !== null ? OAuthConnection::query()->find($source->oauth_connection_id) : null) ?? self::connection();
        if ($connection !== null && $connection->provider === ConnectionProvider::Meta && $connection->isActive()) {
            try {
                $token = app(ConnectionTokens::class)->accessToken($connection);
                if ($token !== '' && ! in_array($token, $tokens, true)) {
                    $tokens['connection'] = $token;
                }
            } catch (ConnectionError) {
                // sin token de la conexión se queda con el de la página
            }
        }

        return $tokens;
    }

    /**
     * Un error de permisos o del token: con otro token o con menos campos puede salir; reintentar igual no sirve. Un límite
     * de Meta (`transient`) nunca lo es, aunque llegue con 400 o 403.
     */
    private static function permanent(Response $response): bool
    {
        if (self::transient($response)) {
            return false;
        }

        return in_array((int) $response->json('error.code'), [10, 100, 190, 200, 3, 803], true) || in_array($response->status(), [400, 401, 403, 404], true);
    }

    /** Un límite de Meta o una falla suya que pasa sola (0.69.9): `is_transient`, `TRANSIENT_CODES`, 429 o 5xx. */
    private static function transient(Response $response): bool
    {
        return $response->json('error.is_transient') === true || in_array((int) $response->json('error.code'), self::TRANSIENT_CODES, true)
            || $response->status() === 429 || $response->serverError();
    }

    /**
     * El lead no trae el nombre del formulario ni el texto de sus preguntas y opciones, solo sus claves: se suman `form_name` y
     * `form_questions`.
     *
     * @param  array<string, mixed>  $lead
     * @return array<string, mixed>
     */
    private function withForm(LeadAdSource $source, array $lead): array
    {
        $formId = is_scalar($lead['form_id'] ?? null) ? (string) $lead['form_id'] : '';
        if ($formId !== '') {
            $lead['form_questions'] = $this->formQuestions($source, $formId);
            $name = $source->form($formId)['name'] ?? $this->formName($source, $formId);
            if ($name !== null) {
                $lead['form_name'] = $name;
            }
        }

        return $lead;
    }

    /**
     * El texto de las preguntas de un formulario y de sus opciones, por clave (0.75.0): de la caché o de Meta (`GET
     * /{form_id}?fields=name,questions{…}`, que de paso deja el nombre). Nunca lanza: sin ellas se guarda la clave en palabras.
     *
     * @return array<string, array{label: string, options: array<string, string>}>
     */
    private function formQuestions(LeadAdSource $source, string $formId): array
    {
        $key = self::formNameKey($source, $formId).':questions';
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $response = $this->meta->get($formId, ['fields' => 'name,questions{key,label,type,options{key,value}}'], (string) $source->secret);
        } catch (Throwable) {
            return [];
        }
        if (! $response->successful()) {
            return [];
        }
        $name = $response->json('name');
        if (is_string($name) && trim($name) !== '') {
            self::rememberFormName($source, $formId, $name);
        }
        $out = [];
        foreach ((array) $response->json('questions', []) as $q) {
            if (! is_array($q) || ! is_string($q['key'] ?? null)) {
                continue;
            }
            $options = [];
            foreach ((array) ($q['options'] ?? []) as $o) {
                if (is_array($o) && is_scalar($o['key'] ?? null) && is_string($o['value'] ?? null) && $o['value'] !== '') {
                    $options[(string) $o['key']] = mb_substr($o['value'], 0, 300);
                }
            }
            $out[AdLeadData::key($q['key'])] = ['label' => is_string($q['label'] ?? null) ? mb_substr(trim($q['label']), 0, 200) : '', 'options' => $options];
        }
        Cache::put($key, $out, now()->addDays(self::FORM_NAME_DAYS));

        return $out;
    }

    /**
     * El nombre de un formulario de la página: de la caché o de Meta (`GET /{form_id}?fields=name`). Nunca lanza: sin
     * nombre, la pantalla muestra el ID como antes.
     */
    public function formName(LeadAdSource $source, string $formId): ?string
    {
        $cached = self::cachedFormName($source, $formId);
        if ($cached !== null) {
            return $cached;
        }
        try {
            $response = $this->meta->get($formId, ['fields' => 'name'], (string) $source->secret);
        } catch (Throwable) {
            return null;
        }
        $name = $response->successful() ? $response->json('name') : null;
        if (! is_string($name) || trim($name) === '') {
            return null;
        }
        self::rememberFormName($source, $formId, $name);

        return self::cachedFormName($source, $formId);
    }

    /** El nombre ya guardado, sin llamar a Meta (para listas). */
    public static function cachedFormName(LeadAdSource $source, string $formId): ?string
    {
        $name = Cache::get(self::formNameKey($source, $formId));

        return is_string($name) && $name !== '' ? $name : null;
    }

    private static function rememberFormName(LeadAdSource $source, string $formId, string $name): void
    {
        Cache::put(self::formNameKey($source, $formId), mb_substr(trim($name), 0, 200), now()->addDays(self::FORM_NAME_DAYS));
    }

    private static function formNameKey(LeadAdSource $source, string $formId): string
    {
        return 'ws:'.$source->workspace_id.':leadform:'.$source->id.':'.sha1($formId);
    }

    /** El error de Meta en palabras para la persona (sin códigos ni pasos de consola). */
    public static function explain(Response $response): string
    {
        $code = (int) $response->json('error.code');

        return match (true) {
            $code === 190 => __('El acceso a la página venció o se revocó. Vuelve a conectar Meta en Conexiones y conecta la página otra vez.'),
            in_array($code, [10, 200, 3], true) || $response->status() === 403 => __('Meta no deja leer los clientes potenciales de esta página: a la conexión le falta el permiso para leerlos o la persona que conectó Meta no administra los anuncios de la página. Vuelve a conectar Meta en Conexiones con una persona que sí los administre y acepta todos los permisos.'),
            default => __('Meta respondió con un error: :msg', ['msg' => MetaProvider::errorMessage($response)]),
        };
    }
}
