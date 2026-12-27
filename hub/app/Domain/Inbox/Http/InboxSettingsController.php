<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Incidents\ReviewIncidents;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Says\RoutingPhrases;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Inbox\Support\ReadReceipts;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Push\PushEndpoint;
use App\Domain\Platform\Support\CurrentImpersonation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ajustes de la bandeja (`settings.inbox` del espacio de trabajo: asignación
 * automática, reglas y, desde la 0.39.0, cómo se reparte, `routing`, con `Support\InboxRouting`; desde la 0.32.0 la bienvenida y la ausencia sin IA, `auto_reply`; desde la 0.47.0 la atención medible, `service`, con `Support\ServiceLevel`) y las suscripciones push de
 * la PWA.
 */
final class InboxSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();

        return response()->json([
            'auto_assign' => $ws->setting('inbox.auto_assign', true) !== false,
            // Las reglas en la forma de la 0.39.0 (las de antes se leen igual) y cómo reparte lo demás.
            'rules' => InboxRouting::rules($ws),
            'routing' => InboxRouting::options($ws),
            'routing_limits' => ['rules' => InboxRouting::MAX_RULES, 'label' => InboxRouting::LABEL_MAX,
                'max_open' => InboxRouting::MAX_OPEN_MAX, 'sticky_days' => InboxRouting::STICKY_DAYS],
            // Los números y las páginas para la condición «Llega a» de una regla.
            'accounts' => ChannelAccount::query()->holdsChats()->where('channel', '!=', 'web')
                ->where('status', '!=', 'deleted')->orderBy('display_name')->limit(50)->get()
                ->map(fn (ChannelAccount $a): array => ['id' => $a->publicId(), 'name' => $a->display_name, 'channel' => $a->channel->value])
                ->values()->all(),
            'push_public_key' => config('services.webpush.public_key'),
            'auto_reply' => $this->autoReplyData(),
            'service' => $this->serviceData(),
            // Si el cliente ve que leyeron su mensaje (0.80.0, `ReadReceipts`).
            'read_receipts' => ReadReceipts::on($ws),
            // «¿Cómo terminó?» (0.88.0): si se pregunta al cerrar y la lista, para que abra al instante (`Outcomes\CloseOutcomes`).
            'close' => CloseOutcomes::options($ws),
            // Avisar cuando muchos escriben por lo mismo (0.93.0, `Incidents\ReviewIncidents`).
            'incidents' => ReviewIncidents::on($ws),
        ]);
    }

    /** PUT inbox/read-receipts {enabled} (0.80.0): mostrarle o no al cliente que ya leyeron su mensaje. */
    public function readReceipts(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $on = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $ws = $this->current->get();
        $settings = (array) ($ws->settings ?? []);
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['read_receipts' => $on]);
        $ws->forceFill(['settings' => $settings])->save();
        $audit->handle('inbox.read_receipts_saved', $ws, ['enabled' => $on], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['read_receipts' => $on]);
    }

    /**
     * PUT inbox/service {response: {enabled, minutes, hours_only, reassign}, rating: {enabled}, idle: {enabled, remind,
     * remind_hours, close_hours, text}} (0.47.0, atención medible, `ServiceLevel`).
     */
    public function service(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'response.enabled' => ['required', 'boolean'],
            'response.minutes' => ['required', 'integer', 'min:'.ServiceLevel::MINUTES_MIN, 'max:'.ServiceLevel::MINUTES_MAX],
            'response.mail_minutes' => ['sometimes', 'integer', 'min:'.ServiceLevel::MINUTES_MIN, 'max:'.ServiceLevel::MINUTES_MAX],
            'response.hours_only' => ['required', 'boolean'],
            'response.reassign' => ['required', 'boolean'],
            'response.away' => ['sometimes', 'boolean'],
            'rating.enabled' => ['required', 'boolean'],
            'idle.enabled' => ['required', 'boolean'],
            'idle.remind' => ['required', 'boolean'],
            'idle.remind_hours' => ['required', 'integer', 'min:'.ServiceLevel::REMIND_MIN, 'max:'.ServiceLevel::REMIND_MAX],
            'idle.close_hours' => ['required', 'integer', 'min:'.ServiceLevel::CLOSE_MIN, 'max:'.ServiceLevel::CLOSE_MAX],
            'idle.text' => ['nullable', 'string', 'max:'.ServiceLevel::TEXT_MAX],
        ], [
            'idle.remind_hours.max' => __('El recordatorio sale antes de 24 horas: después, WhatsApp ya no deja escribirle sin una plantilla.'),
        ]);
        // Una pestaña abierta desde antes no manda «Ausente» (0.88.0) ni el tiempo del correo (0.96.0): quedan como estaban.
        $saved = ServiceLevel::of($this->current->get())['response'];
        $data['response']['away'] ??= $saved['away'];
        $data['response']['mail_minutes'] ??= $saved['mail_minutes'];
        $value = ServiceLevel::normalize($data);
        // El texto de fábrica no se guarda: así cambia con el idioma y con las versiones.
        if ($value['idle']['text'] === ServiceLevel::defaultIdleText()) {
            $value['idle']['text'] = null;
        }
        $ws = $this->current->get();
        $settings = (array) ($ws->settings ?? []);
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['service' => $value]);
        $ws->forceFill(['settings' => $settings])->save();
        $audit->handle('inbox.service_saved', $ws, [
            'response' => $value['response']['enabled'] ? $value['response']['minutes'] : false,
            'rating' => $value['rating']['enabled'],
            'idle' => $value['idle']['enabled'] ? $value['idle']['close_hours'] : false,
        ], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['service' => $this->serviceData()]);
    }

    /** @return array<string, mixed> */
    private function serviceData(): array
    {
        return ServiceLevel::of($this->current->get()) + [
            'default_idle_text' => ServiceLevel::defaultIdleText(),
            'limits' => [
                'minutes' => [ServiceLevel::MINUTES_MIN, ServiceLevel::MINUTES_MAX],
                'remind_hours' => [ServiceLevel::REMIND_MIN, ServiceLevel::REMIND_MAX],
                'close_hours' => [ServiceLevel::CLOSE_MIN, ServiceLevel::CLOSE_MAX],
                'text' => ServiceLevel::TEXT_MAX,
            ],
        ];
    }

    /** PUT inbox/auto-reply {welcome: {enabled, text}, away: {enabled, text}, reply_minutes} (0.32.0, C10). */
    public function autoReply(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'welcome.enabled' => ['required', 'boolean'],
            'welcome.text' => ['nullable', 'string', 'max:'.AutoReply::TEXT_MAX],
            'away.enabled' => ['required', 'boolean'],
            'away.text' => ['nullable', 'string', 'max:'.AutoReply::TEXT_MAX],
            'reply_minutes' => ['required', 'integer', 'min:'.AutoReply::MINUTES_MIN, 'max:'.AutoReply::MINUTES_MAX],
        ]);
        $value = AutoReply::normalize($data);
        foreach (AutoReply::KINDS as $kind) {
            // El texto de fábrica no se guarda: así cambia con el idioma y con las versiones.
            if ($value[$kind]['text'] !== null && $value[$kind]['text'] === AutoReply::defaultText($kind)) {
                $value[$kind]['text'] = null;
            }
        }
        $ws = $this->current->get();
        $settings = (array) ($ws->settings ?? []);
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['auto_reply' => $value]);
        $ws->forceFill(['settings' => $settings])->save();
        $audit->handle('inbox.auto_reply_saved', $ws, ['welcome' => $value['welcome']['enabled'], 'away' => $value['away']['enabled'], 'reply_minutes' => $value['reply_minutes']], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['auto_reply' => $this->autoReplyData()]);
    }

    /** @return array<string, mixed> */
    private function autoReplyData(): array
    {
        $ws = $this->current->get();
        $agent = AgentSettings::current($ws->id);

        return AutoReply::of($ws) + [
            'defaults' => ['welcome' => AutoReply::defaultText('welcome'), 'away' => AutoReply::defaultText('away')],
            'preview' => ['welcome' => AutoReply::text($ws, $agent, 'welcome'), 'away' => AutoReply::text($ws, $agent, 'away')],
            'back_words' => AutoReply::backWords($ws, $agent),
            'text_max' => AutoReply::TEXT_MAX,
        ];
    }

    /**
     * PUT inbox/settings {auto_assign, rules: [{when: {channel?, account?, intent?, label?, from_ad?, hours?, says?}, to: {user|team}}],
     * routing?: {method, max_open, sticky, reopen_offline}} (la forma de antes, `{intent?, label?, user}`, se acepta igual).
     */
    public function update(Request $request, RecordAuditLog $audit, PhraseList $phrases): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'auto_assign' => ['required', 'boolean'],
            'rules' => ['present', 'array', 'max:'.InboxRouting::MAX_RULES],
            'rules.*' => ['array'],
            'rules.*.when' => ['sometimes', 'array'],
            'rules.*.when.channel' => ['nullable', Rule::in(InboxRouting::CHANNELS)],
            'rules.*.when.account' => ['nullable', 'string', 'max:40'],
            'rules.*.when.intent' => ['nullable', Rule::in(InboxRouting::INTENTS)],
            'rules.*.when.label' => ['nullable', 'string', 'max:'.InboxRouting::LABEL_MAX],
            'rules.*.when.from_ad' => ['nullable', 'boolean'],
            'rules.*.when.hours' => ['nullable', Rule::in(InboxRouting::HOURS)],
            'rules.*.when.says' => ['nullable', 'string', 'max:400'], // más larga, `Phrase::problem` lo dice en palabras
            'rules.*.to' => ['sometimes', 'array'],
            'rules.*.to.user' => ['nullable', 'string', 'max:40'],
            'rules.*.to.team' => ['nullable', 'string', 'max:40'],
            'rules.*.intent' => ['nullable', Rule::in(InboxRouting::INTENTS)],
            'rules.*.label' => ['nullable', 'string', 'max:'.InboxRouting::LABEL_MAX],
            'rules.*.user' => ['nullable', 'string', 'max:40'],
            'routing' => ['sometimes', 'array'],
            'routing.method' => ['required_with:routing', Rule::in(InboxRouting::METHODS)],
            'routing.max_open' => ['nullable', 'integer', 'min:1', 'max:'.InboxRouting::MAX_OPEN_MAX],
            'routing.sticky' => ['required_with:routing', 'boolean'],
            'routing.reopen_offline' => ['required_with:routing', 'boolean'],
        ]);
        $ws = $this->current->get();
        $agents = AssignConversation::agents($ws->id);
        $rules = [];
        // Lo validado arma el arreglo en el orden de las reglas de validación, no en el de la lista: el orden manda (gana
        // la primera regla que cumple), así que se vuelve a ordenar.
        $raws = (array) $data['rules'];
        ksort($raws);
        foreach ($raws as $i => $raw) {
            $raw = (array) $raw;
            if (isset($raw['when']['from_ad'])) {
                $raw['when']['from_ad'] = (bool) $raw['when']['from_ad'];
            }
            $rule = InboxRouting::upgrade($raw);
            if ($rule === null) {
                throw ValidationException::withMessages(["rules.{$i}" => __('Cada regla necesita al menos una condición y a quién le llega.')]);
            }
            if (isset($rule['to']['user'])) {
                $user = PrefixedId::decode(User::ID_PREFIX, $rule['to']['user']);
                if ($user === null || ! in_array($user, $agents, true)) {
                    throw ValidationException::withMessages(["rules.{$i}.to" => __('Esa persona no atiende la bandeja.')]);
                }
            } elseif (InboxTeam::findByPublicId((string) ($rule['to']['team'] ?? '')) === null) {
                throw ValidationException::withMessages(["rules.{$i}.to" => __('Ese equipo ya no existe.')]);
            }
            if (is_string($rule['when']['account'] ?? null) && ChannelAccount::findByPublicId($rule['when']['account']) === null) {
                throw ValidationException::withMessages(["rules.{$i}.when.account" => __('Ese número o página ya no está conectado.')]);
            }
            // «Si el cliente dice…» (0.93.0): la idea completa, no la recortada.
            $says = isset($rule['when']['says']) ? $phrases->problem($ws->id, Phrase::clean($raw['when']['says'] ?? null)) : null;
            if ($says !== null) {
                throw ValidationException::withMessages(["rules.{$i}.when.says" => $says]);
            }
            $rules[] = $rule;
        }
        $full = $data['auto_assign'] ? $phrases->full($ws->id, RoutingPhrases::of($rules), RoutingPhrases::OWNER) : null;
        if ($full !== null) {
            throw ValidationException::withMessages(['rules' => $full]);
        }
        $settings = (array) ($ws->settings ?? []);
        $inbox = ['auto_assign' => (bool) $data['auto_assign'], 'rules' => $rules];
        if (isset($data['routing'])) {
            $max = $data['routing']['max_open'] ?? null;
            $inbox['routing'] = ['method' => (string) $data['routing']['method'], 'max_open' => $max !== null ? (int) $max : null,
                'sticky' => (bool) $data['routing']['sticky'], 'reopen_offline' => (bool) $data['routing']['reopen_offline']];
        }
        // Lo demás de la bandeja (la bienvenida y la ausencia, 0.32.0) se queda como estaba.
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), $inbox);
        $ws->forceFill(['settings' => $settings])->save();
        $routing = InboxRouting::options($ws);
        $audit->handle('inbox.settings_updated', $ws, ['auto_assign' => (bool) $data['auto_assign'], 'rules' => count($rules),
            'method' => $routing['method'], 'max_open' => $routing['max_open'], 'sticky' => $routing['sticky']],
            $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return $this->show();
    }

    /**
     * POST inbox/push/subscriptions {endpoint, keys: {p256dh, auth}}
     *
     * El endpoint solo puede ser de un servicio de push de los navegadores (`PushEndpoint::HOSTS`, revisión 2026-12): el
     * hub lo llama después, así que otro host sería una puerta para llamar a la red interna (SSRF). Las llaves se
     * revisan igual que en la tienda (`ShopperPush`).
     */
    public function subscribe(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:200'],
            'keys.auth' => ['required', 'string', 'max:100'],
        ]);
        if (! PushEndpoint::allowed($data['endpoint'])) {
            throw ValidationException::withMessages(['endpoint' => (string) __('Este navegador usa un servicio de notificaciones que no admitimos. Prueba con Chrome, Edge, Firefox o Safari.')]);
        }
        if (! PushEndpoint::validKey($data['keys']['p256dh'], PushEndpoint::P256DH_BYTES) || ! PushEndpoint::validKey($data['keys']['auth'], PushEndpoint::AUTH_BYTES)) {
            throw ValidationException::withMessages(['keys' => (string) __('Las llaves de la suscripción del navegador no son válidas. Vuelve a activar las notificaciones.')]);
        }
        $userId = (string) $request->user()?->getAuthIdentifier();
        $hash = hash('sha256', (string) $data['endpoint']);
        // El navegador ahora lo usa esta persona (0.78.0): los avisos de quien lo usaba antes, en cualquier negocio, ya no
        // llegan a él.
        PushSubscription::withoutWorkspaceScope()->where('endpoint_hash', $hash)->where('user_id', '!=', $userId)->delete();
        $sub = PushSubscription::query()->firstOrNew(['user_id' => $userId, 'endpoint_hash' => $hash]);
        $sub->fill(['workspace_id' => $this->current->id(), 'endpoint' => (string) $data['endpoint'],
            'keys' => ['p256dh' => (string) $data['keys']['p256dh'], 'auth' => (string) $data['keys']['auth']],
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255)])->save();

        return response()->json(['id' => $sub->publicId()], 201);
    }

    /**
     * POST inbox/push/subscriptions/check {endpoint}: ¿este navegador recibe los avisos de este negocio? (0.78.0) `key` es la llave
     * con la que avisa el hub ahora (0.84.0): una suscripción hecha con otra ya no recibe ninguno. Sin suscripción, `endpoint: null`.
     */
    public function subscribed(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $endpoint = $request->validate(['endpoint' => ['present', 'nullable', 'string', 'max:1000']])['endpoint'];
        $here = PushSubscription::query()->where('user_id', (string) $request->user()?->getAuthIdentifier())->where('endpoint_hash', hash('sha256', (string) $endpoint));
        // Quien entró como otra persona no recibe sus notificaciones (0.85.0). Hasta la 0.84.0 este navegador podía quedar registrado a nombre
        // de ella y seguían llegando al salir: se quita aquí, que es lo que pregunta la app al abrirse.
        if (CurrentImpersonation::active()) {
            $here->delete();
        }

        return response()->json([
            'active' => $endpoint !== null && $here->exists(),
            'key' => config('services.webpush.public_key'),
        ]);
    }

    /**
     * POST inbox/push/subscriptions/test {endpoint}: un aviso de prueba, solo a este navegador (0.85.0). `sent` en falso: el servicio de
     * avisos del navegador no lo recibió; `active` en falso: la suscripción ya no existe (venció) y hay que activarlos otra vez.
     */
    public function tryPush(Request $request, PushNotifier $push): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $hash = hash('sha256', (string) $request->validate(['endpoint' => ['required', 'string', 'max:1000']])['endpoint']);
        $userId = (string) $request->user()?->getAuthIdentifier();
        $own = fn (): bool => PushSubscription::query()->where('user_id', $userId)->where('endpoint_hash', $hash)->exists();
        if (! $own()) {
            return response()->json(['sent' => false, 'active' => false]);
        }
        $ws = $this->current->get();
        $message = new PushMessage(__('Así te llegan las notificaciones'), '/w/'.$ws->publicId().'/celular',
            __('Este dispositivo ya las recibe, aunque la app esté cerrada.'), 'igr-test');
        $sent = $push->notify($ws->id, $userId, $message, $hash);

        return response()->json(['sent' => $sent > 0, 'active' => $own()]);
    }

    /** DELETE inbox/push/subscriptions {endpoint}: solo en este negocio */
    public function unsubscribe(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        PushSubscription::query()->where('user_id', (string) $request->user()?->getAuthIdentifier())->where('endpoint_hash', hash('sha256', (string) $data['endpoint']))->delete();

        return response()->json(['ok' => true]);
    }
}
