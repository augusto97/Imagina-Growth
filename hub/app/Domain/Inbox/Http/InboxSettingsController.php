<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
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
 * automática y reglas; desde la 0.32.0 la bienvenida y la ausencia sin IA, `auto_reply`) y las suscripciones push de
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
            'rules' => array_values((array) $ws->setting('inbox.rules', [])),
            'push_public_key' => config('services.webpush.public_key'),
            'auto_reply' => $this->autoReplyData(),
        ]);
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

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'auto_assign' => ['required', 'boolean'],
            'rules' => ['present', 'array', 'max:30'],
            'rules.*.intent' => ['nullable', Rule::in(['purchase', 'support', 'complaint', 'personal', 'other'])],
            'rules.*.label' => ['nullable', 'string', 'max:32'],
            'rules.*.user' => ['required', 'string', 'max:40'],
        ]);
        $agents = AssignConversation::agents($this->current->id());
        $rules = [];
        foreach ((array) $data['rules'] as $i => $rule) {
            $user = PrefixedId::decode(User::ID_PREFIX, (string) $rule['user']);
            if ($user === null || ! in_array($user, $agents, true)) {
                throw ValidationException::withMessages(["rules.{$i}.user" => __('Esa persona no atiende la bandeja.')]);
            }
            if (($rule['intent'] ?? null) === null && ($rule['label'] ?? null) === null) {
                throw ValidationException::withMessages(["rules.{$i}" => __('Cada regla necesita una intención o una etiqueta.')]);
            }
            $rules[] = array_filter(['intent' => $rule['intent'] ?? null, 'label' => $rule['label'] ?? null, 'user' => (string) $rule['user']], fn ($v) => $v !== null);
        }
        $ws = $this->current->get();
        $settings = (array) ($ws->settings ?? []);
        // Lo demás de la bandeja (la bienvenida y la ausencia, 0.32.0) se queda como estaba.
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['auto_assign' => (bool) $data['auto_assign'], 'rules' => $rules]);
        $ws->forceFill(['settings' => $settings])->save();

        return $this->show();
    }

    /** POST inbox/push/subscriptions {endpoint, keys: {p256dh, auth}} */
    public function subscribe(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:200'],
            'keys.auth' => ['required', 'string', 'max:100'],
        ]);
        $userId = (string) $request->user()?->getAuthIdentifier();
        $hash = hash('sha256', (string) $data['endpoint']);
        $sub = PushSubscription::query()->firstOrNew(['user_id' => $userId, 'endpoint_hash' => $hash]);
        $sub->fill(['workspace_id' => $this->current->id(), 'endpoint' => (string) $data['endpoint'],
            'keys' => ['p256dh' => (string) $data['keys']['p256dh'], 'auth' => (string) $data['keys']['auth']],
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255)])->save();

        return response()->json(['id' => $sub->publicId()], 201);
    }

    /** DELETE inbox/push/subscriptions {endpoint} */
    public function unsubscribe(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        PushSubscription::query()->where('user_id', (string) $request->user()?->getAuthIdentifier())->where('endpoint_hash', hash('sha256', (string) $data['endpoint']))->delete();

        return response()->json(['ok' => true]);
    }
}
