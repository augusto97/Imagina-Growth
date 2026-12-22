<?php

declare(strict_types=1);

namespace App\Domain\Capture\Http;

use App\Domain\Capture\LeadAds\AdLeadData;
use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Capture\LeadAds\MetaLeadAds;
use App\Domain\Capture\LeadAds\ProcessAdLead;
use App\Domain\Capture\LeadAds\RecoverAdLeads;
use App\Domain\Capture\LeadAds\SyncLinkedInLeads;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Assets\LinkedInAssets;
use App\Domain\Connections\Assets\MetaAssets;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\LinkedInProvider;
use App\Domain\Connections\Providers\MetaProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Leads de anuncios en el panel (modulos.md M18 «Leads de anuncios»): el estado de Meta Lead Ads (la conexión, los
 * permisos que faltan dichos en palabras y las páginas suscritas), del webhook de los formularios de Google Ads (la URL
 * y la clave, que se ve una sola vez y se puede rotar) y de LinkedIn (0.66.0: la cuenta publicitaria, la última
 * revisión y el motivo de una falla en palabras), la asignación de las casillas de consentimiento por formulario
 * y los últimos leads recibidos. Ver: `viewDashboards`; cambiar: `manageServices` (con auditoría). Conectar exige el
 * módulo `services` del plan. Nunca devuelve tokens ni la clave guardada.
 */
final class LeadAdsController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET capture/lead-ads */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(['meta' => $this->metaState(), 'google' => $this->googleState(), 'linkedin' => $this->linkedinState()]);
    }

    /**
     * POST capture/lead-ads/linkedin {ad_account?}: empieza a recibir los leads de la cuenta publicitaria de LinkedIn (la
     * elegida en la conexión si no se manda otra). La primera revisión trae los últimos días.
     */
    public function enableLinkedIn(Request $request, LinkedInLeads $leads, LinkedInAssets $assets): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate(['ad_account' => ['sometimes', 'nullable', 'string', 'regex:/^urn:li:sponsoredAccount:\d{1,30}$/']]);
        $connection = LinkedInLeads::connection();
        if ($connection === null || ! $connection->isActive()) {
            throw ValidationException::withMessages(['connection' => __('Conecta LinkedIn en Conexiones para recibir los leads de tus formularios de anuncios.')]);
        }
        if (! LinkedInLeads::canRead($connection)) {
            throw ValidationException::withMessages(['connection' => self::linkedinMissingMessage()]);
        }
        $account = $data['ad_account'] ?? LinkedInAssets::adAccount($connection);
        if (! is_string($account)) {
            throw ValidationException::withMessages(['ad_account' => __('Elige la cuenta publicitaria de LinkedIn.')]);
        }
        try {
            if (LinkedInAssets::adAccount($connection) !== $account) {
                $assets->choose($connection, $account, null, (string) $request->user()?->getAuthIdentifier());
            }
            $source = $leads->enable($connection, $account);
        } catch (ConnectionError $e) {
            throw ValidationException::withMessages(['ad_account' => $e->getMessage()]);
        }
        $this->audit->handle('lead_ads.linkedin_enabled', $source, ['ad_account' => $source->external_id], $this->current->id());

        return response()->json(self::source($source), 201);
    }

    /** DELETE capture/lead-ads/linkedin/{source}: deja de recibir los leads de esa cuenta publicitaria. */
    public function disableLinkedIn(string $source, LinkedInLeads $leads): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($source, LeadAdSource::LINKEDIN);
        $leads->disable($model);
        $this->audit->handle('lead_ads.linkedin_disabled', $model, ['ad_account' => $model->external_id], $this->current->id());

        return response()->json(self::source($model));
    }

    /** POST capture/lead-ads/linkedin/{source}/sync: revisa ahora (una vez por minuto por cuenta). */
    public function syncLinkedIn(string $source): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($source, LeadAdSource::LINKEDIN);
        abort_if($model->status === 'disabled', 409, __('Esa cuenta ya no recibe leads.'));
        $key = 'igr-capture:linkedin-sync:'.$model->id;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return response()->json(['message' => __('Ya se está revisando. Espera un minuto.')], 429);
        }
        RateLimiter::hit($key, 60);
        if ($model->status === 'error') {
            $model->forceFill(['status' => 'active', 'last_error' => null])->save();
        }
        SyncLinkedInLeads::dispatch($model->workspace_id, $model->id);

        return response()->json(self::source($model), 202);
    }

    /** GET capture/lead-ads/meta/pages: las páginas que autorizó la conexión de Meta, marcando las suscritas. */
    public function metaPages(MetaAssets $assets): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $connection = $this->metaConnection();
        // Las mismas páginas de Conexiones (0.52.1): también las del token de un usuario del sistema.
        try {
            [$pages, $problem] = $assets->pageList($connection);
        } catch (ConnectionError $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }
        if ($pages === [] && $problem !== null) {
            return response()->json(['message' => $problem, 'reason' => 'provider'], 422);
        }
        $subscribed = LeadAdSource::query()->where('platform', LeadAdSource::META)->where('status', '!=', 'disabled')->pluck('id', 'external_id');

        return response()->json(['data' => array_map(fn (array $p) => ['page_id' => $p['id'], 'name' => $p['name'],
            'source_id' => isset($subscribed[$p['id']]) ? PrefixedId::encode(LeadAdSource::ID_PREFIX, (string) $subscribed[$p['id']]) : null], $pages)]);
    }

    /** POST capture/lead-ads/meta/pages {page_id}: suscribe la página a `leadgen` con el token de la página. */
    public function subscribeMeta(Request $request, MetaAssets $assets, MetaLeadAds $leadAds): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate(['page_id' => ['required', 'string', 'regex:/^\d{1,40}$/']]);
        $connection = $this->metaConnection();
        $missing = MetaLeadAds::missingScopes($connection);
        if ($missing !== []) {
            throw ValidationException::withMessages(['page_id' => self::missingMessage($missing)]);
        }
        $taken = LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::META)->where('external_id', $data['page_id'])
            ->where('status', '!=', 'disabled')->where('workspace_id', '!=', $this->current->id())->exists();
        if ($taken) {
            throw ValidationException::withMessages(['page_id' => __('Esa página ya recibe sus clientes potenciales en otro espacio de trabajo.')]);
        }
        try {
            $page = $assets->pageToken($connection, (string) $data['page_id']);
        } catch (ConnectionError $e) {
            throw ValidationException::withMessages(['page_id' => $e->getMessage()]);
        }
        $error = $leadAds->subscribe($page['id'], $page['access_token']);
        $source = LeadAdSource::query()->where('platform', LeadAdSource::META)->where('external_id', $page['id'])->first() ?? new LeadAdSource([
            'workspace_id' => $this->current->id(), 'platform' => LeadAdSource::META, 'external_id' => $page['id'],
        ]);
        $source->forceFill([
            'name' => mb_substr($page['name'], 0, 160),
            'secret' => $page['access_token'],
            'oauth_connection_id' => $connection->id,
            'status' => $error === null ? 'active' : 'error',
            'last_error' => $error !== null ? mb_substr(__('No se pudo suscribir la página a los clientes potenciales: :msg', ['msg' => $error]), 0, 500) : null,
        ])->save();
        $this->audit->handle('lead_ads.meta_page_connected', $source, ['page' => $page['id'], 'ok' => $error === null], $this->current->id());

        return response()->json(self::source($source), $error === null ? 201 : 422);
    }

    /**
     * DELETE capture/lead-ads/meta/pages/{source}: deja de recibir los clientes potenciales de la página. En Meta la página
     * sigue suscrita a `leadgen` (0.69.4: la lista de la página es una sola y Messenger la volvería a pedir); los avisos
     * que lleguen se ignoran con el motivo `disabled` en el log, también si la página está conectada en Messenger.
     */
    public function unsubscribeMeta(string $source): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($source, LeadAdSource::META);
        $model->forceFill(['status' => 'disabled', 'secret' => null])->save();
        $this->audit->handle('lead_ads.meta_page_disconnected', $model, ['page' => $model->external_id], $this->current->id());

        return response()->json(self::source($model));
    }

    /**
     * GET capture/lead-ads/sources/{source}/forms: los formularios con sus preguntas y casillas (Meta, por la Graph API) o
     * los que ya mandaron leads (Google), con lo asignado a cada uno.
     */
    public function forms(string $source, MetaLeadAds $leadAds, LinkedInLeads $linkedin): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($source);
        if ($model->platform === LeadAdSource::META || $model->platform === LeadAdSource::LINKEDIN) {
            try {
                $forms = $model->platform === LeadAdSource::META ? $leadAds->forms($model) : $linkedin->forms($model);
            } catch (ConnectionError $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        } else {
            $forms = $this->googleForms($model);
        }

        return response()->json(['data' => array_map(fn (array $f) => $f + ['mapping' => $model->form($f['id']),
            'recover' => $model->platform === LeadAdSource::META ? RecoverAdLeads::state($model, $f['id']) : null], $forms)]);
    }

    /**
     * POST capture/lead-ads/sources/{source}/forms/{form}/recover: «Traer los que faltan» (0.80.0), los leads de los últimos 90
     * días de ese formulario de Meta que no llegaron. Corre en la cola; GET a la misma ruta dice cómo va.
     */
    public function recover(string $source, string $form, MetaLeadAds $leadAds): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($source, LeadAdSource::META);
        abort_if($model->status === 'disabled', 409, __('Esa página ya no recibe leads.'));
        if ((RecoverAdLeads::state($model, $form)['status'] ?? null) !== 'running') {
            try {
                abort_unless(in_array($form, $leadAds->formIds($model), true), 404);
            } catch (ConnectionError $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            RecoverAdLeads::start($model, $form);
            $this->audit->handle('lead_ads.recover_started', $model, ['form' => $form], $this->current->id());
        }

        return response()->json(['recover' => RecoverAdLeads::state($model, $form)], 202);
    }

    /** GET capture/lead-ads/sources/{source}/forms/{form}/recover */
    public function recoverState(string $source, string $form): JsonResponse
    {
        Gate::authorize('ws.manageServices');

        return response()->json(['recover' => RecoverAdLeads::state($this->find($source, LeadAdSource::META), $form)]);
    }

    /** PUT capture/lead-ads/sources/{source}/forms/{form} {consent: [{key, channel}], service_key?, skip?: [key]} */
    public function saveForm(Request $request, string $source, string $form, MetaLeadAds $leadAds, LinkedInLeads $linkedin): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,64}$/', $form) === 1, 404);
        $model = $this->find($source);
        $data = $request->validate([
            'consent' => ['present', 'array', 'max:3'],
            'consent.*.key' => ['required', 'string', 'max:80'],
            'consent.*.channel' => ['required', Rule::in(['email', 'whatsapp', 'sms'])],
            'service_key' => ['nullable', 'string', 'max:80'],
            'skip' => ['sometimes', 'array', 'max:60'],
            'skip.*' => ['string', 'max:80'],
        ]);
        $known = null;
        $name = null;
        if ($model->platform === LeadAdSource::META || $model->platform === LeadAdSource::LINKEDIN) {
            try {
                $found = collect($model->platform === LeadAdSource::META ? $leadAds->forms($model) : $linkedin->forms($model))->firstWhere('id', $form);
            } catch (ConnectionError $e) {
                throw ValidationException::withMessages(['consent' => $e->getMessage()]);
            }
            abort_if($found === null, 404);
            $name = $found['name'];
            $known = ['questions' => collect($found['questions'])->keyBy('key'), 'checkboxes' => collect($found['checkboxes'])->keyBy('key')];
        }
        $consent = [];
        foreach ((array) $data['consent'] as $i => $rule) {
            $key = AdLeadData::key((string) $rule['key']);
            $text = null;
            if ($known !== null) {
                $box = $known['checkboxes']->get($key);
                if ($box === null && ! $known['questions']->has($key)) {
                    throw ValidationException::withMessages(["consent.{$i}.key" => __('Esa pregunta o casilla no está en el formulario.')]);
                }
                // Nada pre-marcado (cumplimiento.md §2): una casilla marcada por defecto no prueba que la persona aceptara.
                if ($box !== null && $box['checked_by_default']) {
                    throw ValidationException::withMessages(["consent.{$i}.key" => __('Esa casilla viene marcada por defecto en el formulario de Meta: no sirve como consentimiento. Desmárcala en el formulario y vuelve a intentarlo.')]);
                }
                $text = $box['text'] ?? $known['questions']->get($key)['label'] ?? null;
            }
            $consent[] = ['key' => $key, 'channel' => (string) $rule['channel'], 'text' => $text !== null ? mb_substr((string) $text, 0, 600) : null];
        }
        $settings = (array) ($model->settings ?? []);
        $settings['forms'] = (array) ($settings['forms'] ?? []);
        $settings['forms'][$form] = array_filter([
            'name' => $name ?? ($settings['forms'][$form]['name'] ?? null),
            'consent' => $consent,
            'service_key' => isset($data['service_key']) && is_string($data['service_key']) && $data['service_key'] !== '' ? AdLeadData::key($data['service_key']) : null,
            'skip' => array_values(array_unique(array_map(AdLeadData::key(...), $data['skip'] ?? (array) ($settings['forms'][$form]['skip'] ?? [])))) ?: null,
        ], fn ($v) => $v !== null);
        $model->forceFill(['settings' => $settings])->save();
        $this->audit->handle('lead_ads.form_mapped', $model, ['form' => $form, 'channels' => array_column($consent, 'channel')], $this->current->id());

        return response()->json(['mapping' => $model->form($form)]);
    }

    /**
     * POST capture/lead-ads/google: crea el webhook o rota su clave. La clave solo se ve en esta respuesta: se guarda
     * cifrada y Google la manda en cada aviso (`google_key`).
     */
    public function google(): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $source = LeadAdSource::query()->where('platform', LeadAdSource::GOOGLE)->first() ?? new LeadAdSource([
            'workspace_id' => $this->current->id(), 'platform' => LeadAdSource::GOOGLE, 'name' => 'Google Ads',
            'token' => 'glf_'.Str::random(32),
        ]);
        $rotated = $source->exists;
        $key = Str::random(40);
        $source->forceFill(['secret' => $key, 'status' => 'active', 'last_error' => null])->save();
        $this->audit->handle($rotated ? 'lead_ads.google_key_rotated' : 'lead_ads.google_enabled', $source, [], $this->current->id());

        return response()->json($this->googleState() + ['key' => $key], $rotated ? 200 : 201);
    }

    /** DELETE capture/lead-ads/google: apaga el webhook (los avisos responden 404). */
    public function disableGoogle(): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $source = LeadAdSource::query()->where('platform', LeadAdSource::GOOGLE)->first();
        abort_if($source === null, 404);
        $source->forceFill(['status' => 'disabled', 'secret' => null])->save();
        $this->audit->handle('lead_ads.google_disabled', $source, [], $this->current->id());

        return response()->json($this->googleState());
    }

    /** GET capture/lead-ads/leads?platform=meta|google|linkedin&status= : los últimos 50 (los de prueba, marcados). */
    public function leads(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $full = Gate::allows('ws.viewAllContacts');
        $platform = $request->query('platform');
        $status = $request->query('status');
        $rows = LeadAdLead::query()
            ->when(in_array($platform, [LeadAdSource::META, LeadAdSource::GOOGLE, LeadAdSource::LINKEDIN], true), fn ($q) => $q->where('platform', $platform))
            ->when(in_array($status, ['received', 'processed', 'failed', 'test', 'skipped'], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('received_at')->limit(50)->get(); // por cuándo entró: un recuperado trae su fecha vieja (0.80.0)
        $contacts = Contact::query()->whereIn('id', $rows->pluck('contact_id')->filter()->all())->get()->keyBy('id');
        $sources = LeadAdSource::query()->whereIn('id', $rows->pluck('source_id')->unique()->all())->get()->keyBy('id');

        return response()->json(['data' => $rows->map(function (LeadAdLead $r) use ($contacts, $full, $sources): array {
            $contact = $r->contact_id !== null ? $contacts->get($r->contact_id) : null;
            $data = (array) ($r->data ?? []);
            // Los leads de Meta de antes de la 0.44.1 no guardaron el nombre: el de los ajustes o el que ya se pidió a Meta.
            $source = $sources->get($r->source_id);
            $formName = $data['form_name'] ?? ($source !== null && $r->form_id !== null
                ? ($source->form($r->form_id)['name'] ?? MetaLeadAds::cachedFormName($source, $r->form_id)) : null);

            return [
                'id' => $r->publicId(),
                'platform' => $r->platform,
                'status' => $r->status,
                'is_test' => $r->is_test,
                'recovered' => $r->recovered,
                'error' => $r->error,
                // 0.69.5: lo que no se pudo guardar del lead (correo o teléfono que no sirven, datos de prueba de Meta).
                'warnings' => array_values(array_filter((array) ($data['warnings'] ?? []), 'is_string')),
                'form_id' => $r->form_id,
                'form_name' => $formName,
                'campaign' => ['id' => $r->campaign_id, 'name' => $data['campaign_name'] ?? null],
                'adset' => ['id' => $r->adset_id, 'name' => $data['adset_name'] ?? null],
                'ad' => ['id' => $r->ad_id, 'name' => $data['ad_name'] ?? null],
                'consents' => $r->consents ?? [],
                'lead_id' => $r->lead_id !== null ? 'ld_'.$r->lead_id : null,
                'contact' => $contact !== null ? [
                    'id' => $contact->publicId(),
                    'name' => trim(($contact->first_name ?? '').' '.($contact->last_name ?? '')) ?: null,
                    'email' => $full ? $contact->email : ($contact->email !== null ? Pii::maskEmail($contact->email) : null),
                    'phone' => $full ? $contact->phone : ($contact->phone !== null ? Pii::maskPhone($contact->phone) : null),
                ] : null,
                'received_at' => $r->received_at->toIso8601String(),
                'processed_at' => $r->processed_at?->toIso8601String(),
            ];
        })->values()]);
    }

    /** POST capture/lead-ads/leads/{lead}/retry: vuelve a procesar un lead que falló (p. ej. después de reconectar). */
    public function retry(string $lead): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $row = LeadAdLead::findByPublicId($lead);
        abort_if($row === null, 404);
        abort_unless($row->status === 'failed', 409, __('Solo se reintenta un lead que falló.'));
        $source = LeadAdSource::query()->find($row->source_id);
        if ($source !== null && $source->status === 'error') {
            $source->forceFill(['status' => 'active', 'last_error' => null])->save();
        }
        $row->forceFill(['status' => 'received', 'error' => null])->save();
        ProcessAdLead::dispatch($row->workspace_id, $row->id);

        return response()->json(['status' => $row->fresh()?->status]);
    }

    /** @return array<string, mixed> */
    private function metaState(): array
    {
        $connection = MetaLeadAds::connection();
        $sources = LeadAdSource::query()->where('platform', LeadAdSource::META)->where('status', '!=', 'disabled')->orderBy('created_at')->get();
        $missing = $connection !== null ? MetaLeadAds::missingScopes($connection) : [];
        [$status, $message] = match (true) {
            (new MetaProvider)->missing() !== [] => ['not_configured', self::notConfiguredMessage()],
            $connection === null => ['not_connected', __('Conecta Meta en Conexiones para recibir aquí los clientes potenciales de tus anuncios de Facebook e Instagram.')],
            ! $connection->isActive() => ['reconnect', __('La conexión con Meta se cerró o venció. Vuelve a conectarla en Conexiones.')],
            $missing !== [] => ['missing_permissions', self::missingMessage($missing)],
            $sources->contains(fn (LeadAdSource $s) => $s->status === 'error') => ['error', (string) $sources->firstWhere('status', 'error')?->last_error],
            $sources->isEmpty() => ['ready', __('Elige la página de Facebook de tus anuncios para empezar a recibir sus clientes potenciales.')],
            default => ['active', __('Recibiendo los clientes potenciales de tus anuncios.')],
        };

        return [
            'status' => $status,
            'message' => $message,
            'connection' => $connection !== null ? ['id' => $connection->publicId(), 'status' => $connection->status, 'account_name' => $connection->account_name] : null,
            'missing_permissions' => $missing,
            'pages' => $sources->map(fn (LeadAdSource $s) => self::source($s))->values()->all(),
        ];
    }

    /**
     * Sin la app de Meta de la plataforma (0.33.0, revisión de módulos K15): al dueño del negocio no se lo manda a
     * «Plataforma → Ajustes → Meta», que no ve; se le dice qué pasa y a quién pedírselo. Solo el administrador de la
     * plataforma recibe la ruta del ajuste.
     */
    private static function notConfiguredMessage(): string
    {
        $user = request()->user();
        if ($user !== null && (bool) ($user->getAttributes()['is_platform_admin'] ?? false)) {
            return __('Esta instalación todavía no tiene la app de Meta configurada. Complétala en Plataforma → Ajustes → Meta y aquí podrás conectar la página de tus anuncios.');
        }

        return __('Recibir aquí los clientes potenciales de tus anuncios de Facebook e Instagram todavía no está disponible en tu cuenta. Pídele a quien te dio acceso a la plataforma (tu agencia o el soporte) que lo active; mientras tanto, los ves en el Centro de anuncios de Meta.');
    }

    /** @return array<string, mixed> */
    private function googleState(): array
    {
        $source = LeadAdSource::query()->where('platform', LeadAdSource::GOOGLE)->first();
        $active = $source !== null && $source->status === 'active' && $source->secret !== null;

        return [
            'status' => $active ? 'active' : 'not_configured',
            'message' => $active
                ? __('Pega la URL y la clave en Google Ads → el formulario de clientes potenciales → Integración de webhook, y usa «Enviar datos de prueba».')
                : __('Genera la URL y la clave del webhook para recibir aquí los clientes potenciales de tus formularios de Google Ads.'),
            'webhook_url' => $active ? rtrim((string) config('app.url'), '/').'/webhooks/google/lead-forms/'.$source->token : null,
            'key_hint' => $active ? '••••'.substr((string) $source->secret, -4) : null,
            'source' => $source !== null ? self::source($source) : null,
        ];
    }

    /**
     * LinkedIn (0.66.0): la conexión, la cuenta publicitaria elegida, lo que le falta a la app dicho en palabras y las
     * cuentas que reciben leads con su última revisión.
     *
     * @return array<string, mixed>
     */
    private function linkedinState(): array
    {
        $connection = LinkedInLeads::connection();
        $sources = LeadAdSource::query()->where('platform', LeadAdSource::LINKEDIN)->where('status', '!=', 'disabled')->orderBy('created_at')->get();
        $account = $connection !== null ? LinkedInAssets::adAccount($connection) : null;
        [$status, $message] = match (true) {
            (new LinkedInProvider)->missing() !== [] => ['not_configured', self::linkedinNotConfiguredMessage()],
            $connection === null => ['not_connected', __('Conecta LinkedIn en Conexiones para recibir aquí los leads de tus formularios de anuncios de LinkedIn.')],
            ! $connection->isActive() => ['reconnect', __('La conexión con LinkedIn se cerró o venció. Vuelve a conectarla en Conexiones.')],
            ! LinkedInLeads::canRead($connection) => ['missing_permissions', self::linkedinMissingMessage()],
            $sources->contains(fn (LeadAdSource $s) => $s->status === 'error') => ['error', (string) $sources->firstWhere('status', 'error')?->last_error],
            $sources->isEmpty() => ['ready', $account !== null
                ? __('Todo listo: prende la cuenta publicitaria para empezar a recibir sus leads.')
                : __('Elige la cuenta publicitaria de LinkedIn de tus anuncios para empezar a recibir sus leads.')],
            default => ['active', __('Recibiendo los leads de tus formularios de LinkedIn. Se revisan cada 10 minutos.')],
        };
        $accounts = $connection !== null ? array_values(array_map(fn ($a) => ['urn' => (string) $a['urn'], 'name' => (string) ($a['name'] ?? '')],
            array_filter((array) ($connection->asset('linkedin')['ad_accounts'] ?? []), fn ($a) => is_array($a) && is_string($a['urn'] ?? null)))) : [];

        return [
            'status' => $status,
            'message' => $message,
            'connection' => $connection !== null ? ['id' => $connection->publicId(), 'status' => $connection->status, 'account_name' => $connection->account_name] : null,
            'ad_accounts' => $accounts,
            'ad_account' => $account,
            'accounts' => $sources->map(fn (LeadAdSource $s) => self::source($s))->values()->all(),
        ];
    }

    private static function linkedinMissingMessage(): string
    {
        return __('A la app de LinkedIn le falta el producto Lead Sync API. Mientras LinkedIn lo aprueba, los leads se descargan en Campaign Manager; cuando esté aprobado, vuelve a conectar LinkedIn en Conexiones.');
    }

    private static function linkedinNotConfiguredMessage(): string
    {
        $user = request()->user();
        if ($user !== null && (bool) ($user->getAttributes()['is_platform_admin'] ?? false)) {
            return __('Esta instalación todavía no tiene la app de LinkedIn configurada. Complétala en Plataforma → Ajustes → LinkedIn.');
        }

        return __('Recibir aquí los leads de LinkedIn todavía no está disponible en tu cuenta. Pídele a quien te dio acceso a la plataforma (tu agencia o el soporte) que lo active; mientras tanto, los descargas en Campaign Manager.');
    }

    /** @return array<string, mixed> */
    private static function source(LeadAdSource $s): array
    {
        $since = now()->subDays(30);
        $settings = (array) ($s->settings ?? []);
        $linkedin = $s->platform === LeadAdSource::LINKEDIN;

        return [
            'id' => $s->publicId(),
            'platform' => $s->platform,
            'page_id' => $s->platform === LeadAdSource::META ? $s->external_id : null,
            'name' => $s->name,
            'status' => $s->status,
            'last_error' => $s->last_error,
            'last_lead_at' => $s->last_lead_at?->toIso8601String(),
            'test_received_at' => $s->test_received_at?->toIso8601String(),
            'forms_mapped' => count((array) (($s->settings ?? [])['forms'] ?? [])),
            'leads_30d' => LeadAdLead::query()->where('source_id', $s->id)->where('is_test', false)->where('received_at', '>=', $since)->count(),
            'with_consent_30d' => LeadAdLead::query()->where('source_id', $s->id)->where('is_test', false)->where('received_at', '>=', $since)
                ->whereNotNull('consents')->where('consents', '!=', '[]')->count(),
            'ad_account' => $linkedin ? 'urn:li:sponsoredAccount:'.$s->external_id : null,
            'last_sync_at' => $linkedin && is_string($settings['last_sync_at'] ?? null) ? $settings['last_sync_at'] : null,
            'sync_error' => $linkedin && is_string($settings['sync_error'] ?? null) ? $settings['sync_error'] : null,
            'webhook' => $linkedin ? (is_string($settings['webhook']['status'] ?? null) && $settings['webhook']['status'] === 'active' ? 'active' : 'off') : null,
        ];
    }

    /**
     * Los formularios de Google que ya mandaron leads, con sus preguntas (de lo recibido).
     *
     * @return list<array{id: string, name: string, status: null, questions: list<array{key: string, label: string, type: null}>, checkboxes: list<never>}>
     */
    private function googleForms(LeadAdSource $source): array
    {
        $out = [];
        foreach (LeadAdLead::query()->where('source_id', $source->id)->whereNotNull('form_id')->orderByDesc('received_at')->limit(200)->get() as $row) {
            $form = (string) $row->form_id;
            if (isset($out[$form])) {
                continue;
            }
            $data = (array) ($row->data ?? []);
            $labels = (array) ($data['labels'] ?? []);
            if ($labels === [] && is_array($data['payload'] ?? null)) {
                $labels = AdLeadData::fromGoogle($data['payload'])->labels;
            }
            $out[$form] = ['id' => $form, 'name' => (string) ($source->form($form)['name'] ?? $form), 'status' => null,
                'questions' => array_values(array_map(fn ($k, $l) => ['key' => (string) $k, 'label' => (string) $l, 'type' => null], array_keys($labels), $labels)),
                'checkboxes' => []];
        }

        return array_values($out);
    }

    /** @param list<array{scope: string, label: string}> $missing */
    private static function missingMessage(array $missing): string
    {
        return __('A la conexión con Meta le faltan permisos para: :list. Pide a quien conectó Meta que vuelva a conectarla en Conexiones y acepte todos los permisos.', [
            'list' => implode(', ', array_column($missing, 'label')),
        ]);
    }

    private function metaConnection(): OAuthConnection
    {
        $connection = MetaLeadAds::connection();
        if ($connection === null || ! $connection->isActive()) {
            throw ValidationException::withMessages(['connection' => __('Conecta Meta en Conexiones para recibir los clientes potenciales de tus anuncios.')]);
        }

        return $connection;
    }

    private function find(string $publicId, ?string $platform = null): LeadAdSource
    {
        $source = LeadAdSource::findByPublicId($publicId);
        abort_if($source === null || ($platform !== null && $source->platform !== $platform), 404);

        return $source;
    }
}
