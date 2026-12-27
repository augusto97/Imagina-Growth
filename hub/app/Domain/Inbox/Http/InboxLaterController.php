<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\ScheduledMessages;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\LaterRefused;
use App\Domain\Inbox\Support\LaterTimes;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Recuérdame» y «Enviar más tarde» de un chat (0.32.0, revisión de módulos C7). La misma puerta que enviar
 * (`InboxAccess`). Los recordatorios son de quien los pidió; los mensajes programados los ve y los maneja cualquiera
 * que pueda escribir en el chat.
 */
final class InboxLaterController
{
    public function __construct(private readonly InboxAccess $access, private readonly CurrentWorkspace $current) {}

    /** GET inbox/conversations/{id}/later */
    public function show(Request $request, string $conversation): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $workspace = $this->workspace();
        $userId = InboxAccess::userId($request);
        $account = ChannelAccount::query()->find($c->channel_account_id);
        $channel = $account->channel ?? Channel::WhatsApp;
        $unofficial = $account?->isUnofficial() ?? false;
        // El de un chat pospuesto (0.88.0) no va aquí: el chat ya dice cuándo vuelve (`snoozed_until`).
        $reminders = InboxReminder::query()->where('conversation_id', $c->id)->where('user_id', $userId)->where('status', 'pending')->where('snooze', false)->orderBy('remind_at')->get();
        $scheduled = ScheduledInboxMessage::query()->where('conversation_id', $c->id)->whereIn('status', ['scheduled', 'sending'])->orderBy('send_at')->get();
        $users = User::query()->whereIn('id', $scheduled->pluck('user_id')->unique()->values())->get(['id', 'name'])->keyBy('id');
        $templateIds = $scheduled->where('type', 'template')->map(fn (ScheduledInboxMessage $s) => PrefixedId::decode(Template::ID_PREFIX, (string) (((array) $s->payload)['template_id'] ?? '')))->filter()->unique()->values();
        $templates = Template::query()->whereIn('id', $templateIds)->pluck('name', 'id');
        // Lo que además se hace cuando sale, si se programó con una respuesta rápida (0.88.0).
        $replies = QuickReply::query()->whereIn('id', $scheduled->map(fn (ScheduledInboxMessage $s) => PrefixedId::decode(QuickReply::ID_PREFIX, ((array) $s->payload)['quick_reply_id'] ?? null))->filter()->unique()->values())
            ->get(['id', 'steps'])->keyBy(fn (QuickReply $r): string => $r->publicId());
        $rules = new QuickReplySteps($workspace);
        $does = fn (array $payload): array => array_column($rules->describe($replies->get($payload['quick_reply_id'] ?? '')?->steps), 'text');

        return response()->json(['data' => [
            'presets' => LaterTimes::presets($workspace),
            'max_days' => LaterTimes::MAX_DAYS,
            'timezone' => $workspace->timezone,
            'window' => [
                'none' => $unofficial || $channel->hasNoWindow(),
                'state' => ConversationWindow::state($channel, $c->window_expires_at, $c->last_inbound_at, null, $unofficial),
                'expires_at' => $c->window_expires_at?->toIso8601String(),
                'templates' => $channel === Channel::WhatsApp,
            ],
            'reminders' => $reminders->map(fn (InboxReminder $r) => $this->reminder($workspace, $r))->values(),
            'scheduled' => $scheduled->map(function (ScheduledInboxMessage $s) use ($workspace, $users, $templates, $userId, $does): array {
                $payload = (array) $s->payload;
                $upload = is_array($payload['upload'] ?? null) ? $payload['upload'] : null;
                $templateId = $s->type === 'template' ? PrefixedId::decode(Template::ID_PREFIX, (string) ($payload['template_id'] ?? '')) : null;

                return [
                    'id' => $s->publicId(),
                    'type' => $s->type,
                    'at' => $s->send_at->toIso8601String(),
                    'local' => LaterTimes::local($workspace, CarbonImmutable::parse($s->send_at)),
                    'status' => $s->status,
                    'waiting' => $s->reason !== null ? rtrim(NotYet::why($s->reason), '.') : null, // en palabras (0.84.0, C22)
                    'text' => (string) ($payload['text'] ?? ''), // completo: «Editar» parte de aquí (0.78.0)
                    'file' => $upload !== null ? ['name' => (string) ($upload['name'] ?? ''), 'kind' => (string) ($upload['kind'] ?? 'document')] : null,
                    // Un correo (0.96.0): cuántos archivos más lleva y a quién va en copia.
                    'more_files' => max(0, count(ScheduledMessages::uploads($payload)) - 1), 'cc' => array_column((array) ($payload['cc'] ?? []), 'email'),
                    'template' => $templateId !== null ? (string) ($templates[$templateId] ?? '') : null,
                    'keep_ai' => $s->keep_ai,
                    'cancel_on_reply' => $s->cancel_on_reply,
                    'does' => $does($payload),
                    'by' => ['id' => PrefixedId::encode(User::ID_PREFIX, $s->user_id), 'name' => (string) ($users->get($s->user_id)->name ?? '')],
                    'mine' => $s->user_id === $userId,
                ];
            })->values(),
        ]]);
    }

    /** POST inbox/conversations/{id}/reminders {preset|at, cancel_on_reply?, note?} */
    public function remind(Request $request, string $conversation, ChatReminders $reminders): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate([
            'preset' => ['nullable', Rule::in(LaterTimes::PRESETS)],
            'at' => ['nullable', 'string', 'max:20'],
            'cancel_on_reply' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:'.ChatReminders::NOTE_MAX],
        ]);
        $workspace = $this->workspace();
        try {
            $at = LaterTimes::resolve($workspace, $data['preset'] ?? null, $data['at'] ?? null);
            $reminder = $reminders->create($c, InboxAccess::userId($request), $at, (bool) ($data['cancel_on_reply'] ?? false), $data['note'] ?? null);
        } catch (LaterRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => $this->reminder($workspace, $reminder)], 201);
    }

    /** DELETE inbox/conversations/{id}/reminders/{irm_…} */
    public function forget(Request $request, string $conversation, string $reminder, ChatReminders $reminders): JsonResponse
    {
        // Solo toca lo suyo: también vale si ya no lleva el chat y lo nombraron en él (0.88.0).
        $c = $this->access->open($request, $conversation);
        $id = PrefixedId::decode(InboxReminder::ID_PREFIX, $reminder);
        $row = $id !== null ? InboxReminder::query()->where('conversation_id', $c->id)->where('user_id', InboxAccess::userId($request))->find($id) : null;
        abort_if($row === null, 404);
        try {
            $reminders->cancel($row);
        } catch (LaterRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => ['status' => 'cancelled']]);
    }

    /** POST inbox/conversations/{id}/scheduled {preset|at, type, text?, upload_id?, template_id?, variables?, keep_ai?, cancel_on_reply?} */
    public function schedule(Request $request, string $conversation, ScheduledMessages $messages): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $data = $request->validate([
            'preset' => ['nullable', Rule::in(LaterTimes::PRESETS)],
            'at' => ['nullable', 'string', 'max:20'],
            'type' => ['required', Rule::in(['text', 'media', 'template'])],
            'text' => ['nullable', 'string'], // cuánto cabe lo dice `ScheduledMessages` (0.85.0)
            'upload_id' => ['required_if:type,media', 'nullable', 'string', 'max:40'],
            // Un correo (0.96.0): más archivos y a quién va en copia. Lo revisa `MailDraft`, que dice cuál corregir.
            'files' => ['sometimes', 'nullable', 'array', 'max:10'],
            'files.*' => ['string', 'max:40'],
            'cc' => ['sometimes', 'nullable', 'array', 'max:10'],
            'cc.*' => ['array:email,name'],
            'cc.*.email' => ['required', 'string', 'max:254'],
            'cc.*.name' => ['nullable', 'string', 'max:200'],
            'template_id' => ['required_if:type,template', 'nullable', 'string', 'max:40'],
            'variables' => ['nullable', 'array', 'max:20'],
            'keep_ai' => ['sometimes', 'boolean'],
            'cancel_on_reply' => ['sometimes', 'boolean'],
            'quick_reply_id' => ['sometimes', 'nullable', 'string', 'max:40'], // lo que dice «Y además», cuando salga (0.88.0)
        ]);
        if (! ChatAccess::carries($c, InboxAccess::userId($request), InboxAccess::seesAll())) {
            unset($data['quick_reply_id']); // quien solo entró porque lo nombraron responde, y nada más
        }
        $workspace = $this->workspace();
        try {
            $at = LaterTimes::resolve($workspace, $data['preset'] ?? null, $data['at'] ?? null);
            $scheduled = $messages->schedule($workspace, $c, InboxAccess::userId($request), $at, $data);
        } catch (LaterRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => [
            'id' => $scheduled->publicId(), 'at' => $at->toIso8601String(), 'local' => LaterTimes::local($workspace, $at),
            'message' => __('Sale el :when.', ['when' => LaterTimes::words($workspace, $at)]),
        ]], 201);
    }

    /** PATCH inbox/conversations/{id}/scheduled/{ism_…} {preset|at?, text?, cancel_on_reply?}: «Editar» (0.78.0) */
    public function edit(Request $request, string $conversation, string $scheduled, ScheduledMessages $messages): JsonResponse
    {
        $row = $this->scheduled($request, $conversation, $scheduled);
        $data = $request->validate([
            'preset' => ['nullable', Rule::in(LaterTimes::PRESETS)],
            'at' => ['nullable', 'string', 'max:20'],
            'text' => ['sometimes', 'nullable', 'string'],
            'cancel_on_reply' => ['sometimes', 'boolean'],
        ]);
        $workspace = $this->workspace();
        try {
            $at = isset($data['preset']) || isset($data['at']) ? LaterTimes::resolve($workspace, $data['preset'] ?? null, $data['at'] ?? null) : null;
            $text = array_key_exists('text', $data) ? (string) $data['text'] : null;
            $row = $messages->edit($workspace, $this->access->open($request, $conversation), $row, InboxAccess::userId($request), $at, $text, isset($data['cancel_on_reply']) ? (bool) $data['cancel_on_reply'] : null);
        } catch (LaterRefused $e) {
            return $this->refused($e);
        }
        $sends = CarbonImmutable::parse($row->send_at);

        return response()->json(['data' => [
            'id' => $row->publicId(), 'at' => $sends->toIso8601String(), 'local' => LaterTimes::local($workspace, $sends),
            'message' => __('Sale el :when.', ['when' => LaterTimes::words($workspace, $sends)]),
        ]]);
    }

    /** DELETE inbox/conversations/{id}/scheduled/{ism_…} */
    public function cancel(Request $request, string $conversation, string $scheduled, ScheduledMessages $messages): JsonResponse
    {
        $row = $this->scheduled($request, $conversation, $scheduled);
        try {
            $messages->cancel($this->workspace(), $row, InboxAccess::userId($request));
        } catch (LaterRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => ['status' => 'cancelled']]);
    }

    /** POST inbox/conversations/{id}/scheduled/{ism_…}/send-now */
    public function sendNow(Request $request, string $conversation, string $scheduled, ScheduledMessages $messages): JsonResponse
    {
        $row = $this->scheduled($request, $conversation, $scheduled);
        $workspace = $this->workspace();
        try {
            $result = $messages->sendNow($workspace, $row);
        } catch (LaterRefused $e) {
            return $this->refused($e);
        }
        $message = match ($result['status']) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => null,
            DispatchResult::DEFERRED => NotYet::why($result['reason']).($result['until'] !== null
                ? ' '.__('Sale solo el :when.', ['when' => rtrim(LaterTimes::words($workspace, CarbonImmutable::parse($result['until'])), '.')]) : ''),
            default => ScheduledMessages::failure($row->refresh()) ?? __('No se pudo enviar.'),
        };

        return response()->json(['data' => ['status' => $result['status'], 'message' => $message]]);
    }

    /** Quien solo fue nombrado en el chat (0.88.0) cambia los que programó; los de los demás, no. */
    private function scheduled(Request $request, string $conversation, string $scheduled): ScheduledInboxMessage
    {
        $c = $this->access->open($request, $conversation);
        $id = PrefixedId::decode(ScheduledInboxMessage::ID_PREFIX, $scheduled);
        $row = $id !== null ? ScheduledInboxMessage::query()->where('conversation_id', $c->id)->find($id) : null;
        abort_if($row === null, 404);
        $userId = InboxAccess::userId($request);
        abort_unless($row->user_id === $userId || ChatAccess::carries($c, $userId, InboxAccess::seesAll()), 403, InboxAccess::onlyNamed());

        return $row;
    }

    /** @return array<string, mixed> */
    private function reminder(Workspace $workspace, InboxReminder $r): array
    {
        return [
            'id' => $r->publicId(), 'at' => $r->remind_at->toIso8601String(), 'local' => LaterTimes::local($workspace, CarbonImmutable::parse($r->remind_at)),
            'cancel_on_reply' => $r->cancel_on_reply, 'note' => $r->note,
        ];
    }

    private function refused(LaterRefused $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'offer_template' => $e->offerTemplate], $e->status);
    }

    private function workspace(): Workspace
    {
        return $this->current->get();
    }
}
