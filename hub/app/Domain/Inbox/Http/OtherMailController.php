<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Mailbox\HandleInboundEmail;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailSenders;
use App\Domain\Messaging\Email\Mailbox\OtherMail;
use App\Domain\Messaging\Inbound\InboundRetry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailSender;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Otros correos» (0.96.0, docs/diseno/correo-que-entra.md §3): los que llegaron y no son un chat, «Este sí es un chat», «No es un chat» y lo que
 * se recuerda de cada dirección.
 */
final class OtherMailController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxAccess $access) {}

    /** GET inbox/other-mail?reason=&q=&cursor= */
    public function index(Request $request): JsonResponse
    {
        $mail = $this->mail($request);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', Rule::in(InboundEmail::REASONS)], 'q' => ['sometimes', 'nullable', 'string', 'max:120'], 'cursor' => ['sometimes', 'nullable', 'string', 'max:80']]);
        $page = $mail->page($data['reason'] ?? null, $data['q'] ?? null, $data['cursor'] ?? null);

        // Los motivos para filtrar, en la primera página.
        return response()->json($page + (($data['cursor'] ?? null) === null ? ['reasons' => $mail->reasons()] : []));
    }

    /** GET inbox/other-mail/{iem_…} */
    public function show(Request $request, string $email): JsonResponse
    {
        $mail = $this->mail($request);

        return response()->json(['data' => $mail->read($mail->find($email) ?? abort(404))]);
    }

    /**
     * POST inbox/other-mail/{iem_…}/chat {remember?, confirm?}: «Este sí es un chat». Uno que llegó como spam pide confirmarlo (`needs_confirm`). El que
     * reenvió alguien del equipo va al chat de quien lo escribió.
     */
    public function chat(Request $request, string $email, HandleInboundEmail $handle, MailSenders $senders, AssignConversation $assign): JsonResponse
    {
        $mail = $this->mail($request);
        $data = $request->validate(['remember' => ['sometimes', 'boolean'], 'confirm' => ['sometimes', 'boolean']]);
        $row = $mail->find($email, orChat: true) ?? abort(404);
        $ready = $mail->chat($row);
        $remember = null;
        if ($ready === null) {
            $problem = $mail->problem($row);
            if ($problem !== null) {
                return response()->json(['message' => $problem], $mail->hidden($row) === 'access' ? 403 : 422);
            }
            if ($row->reason === 'spam' && ($data['confirm'] ?? false) !== true) {
                return response()->json(['needs_confirm' => true, 'message' => __('Este correo llegó marcado como spam. Ábrelo como chat solo si reconoces a quien lo mandó.')], 422);
            }
            $workspace = $this->current->get();
            $remember = ($data['remember'] ?? false) === true ? MailSenders::rememberable($workspace, $row) : null;
            $passed = $row->reason === 'forwarded' ? ($row->envelope['passed'] ?? null) : null;
            $userId = InboxAccess::userId($request);
            try {
                $row = $handle->asChat($row, $passed !== null ? new MailAddress($passed['email'], $passed['name'] ?? null) : null, $userId);
            } catch (InboundRetry) {
                return response()->json(['message' => __('Alguien más está pasando este correo a un chat. Vuelve a abrir la lista en unos segundos.')], 409);
            }
            $ready = $mail->chat($row);
            if ($ready === null) {
                return response()->json(['message' => $mail->problem($row) ?? __('No se pudo leer este correo. Pídele a quien lo mandó que lo envíe otra vez.')], 422);
            }
            if ($remember !== null) {
                $senders->remember($workspace, $remember, InboundMailSender::CHAT, $userId);
            }
        }
        $chat = Conversation::findByPublicId($ready) ?? abort(404);
        if ($chat->assignee_id === null && ! $this->access->sees($request, $chat)) {
            $assign->assign($chat, InboxAccess::userId($request), InboxAccess::userId($request)); // quien lo encontró lo puede atender
        }
        $sees = $this->access->sees($request, $chat);

        // Si es el hilo de alguien que ya tiene quien lo atienda, a quien no ve ese chat se le dice con quién quedó.
        return response()->json(['conversation_id' => $sees ? $ready : null, 'with' => $sees ? null : User::query()->whereKey($chat->assignee_id)->value('name'), 'remembered' => $remember]);
    }

    /** POST inbox/conversations/{cnv_…}/not-chat: «No es un chat: que no vuelva a entrar». Lo cierra y lo que llegue después de esa dirección va a «Otros correos». */
    public function notChat(Request $request, string $conversation, UpdateConversation $update, MailSenders $senders): JsonResponse
    {
        $chat = $this->access->find($request, $conversation);
        if (ChannelAccount::query()->find($chat->channel_account_id)?->isMailbox() !== true) {
            return response()->json(['message' => __('Esto es solo para los chats que llegan por correo. Para no recibir más mensajes de esta persona, bloquéala.')], 422);
        }
        $workspace = $this->current->get();
        $last = Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->orderByDesc('id')->value('id');
        $address = $last !== null ? InboundEmail::query()->where('message_id', $last)->first()?->sender()['email'] ?? null : null;
        if ($address === null || Mailboxes::isOwn($address, Mailboxes::own($workspace))) {
            return response()->json(['message' => __('Este chat es de una dirección de tu propio negocio, y esas no se pueden dejar por fuera. Ciérralo si ya no lo necesitas.')], 422);
        }
        $userId = InboxAccess::userId($request);
        $senders->remember($workspace, $address, InboundMailSender::OTHER, $userId);
        $update->status($chat, 'closed', $userId, ['reason' => 'not_chat'], survey: false);
        ConversationEvent::record($workspace->id, $chat->id, HandleInboundEmail::EVENT, $userId, ['state' => 'out']);

        return response()->json(['address' => $address]);
    }

    /** GET inbox/mail-senders: lo que el equipo dijo de cada dirección, lo último primero. */
    public function senders(): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $rows = InboundMailSender::query()->orderByDesc('updated_at')->orderByDesc('id')->limit(500)->get();
        $names = User::query()->whereIn('id', $rows->pluck('said_by')->filter()->unique()->values())->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn (InboundMailSender $s): array => ['id' => $s->publicId(), 'address' => $s->address, 'goes_to' => $s->goes_to,
            'by' => $names->get((string) $s->said_by), 'at' => $s->updated_at->toIso8601String()])->all()]);
    }

    /** DELETE inbox/mail-senders/{ims_…} */
    public function forget(Request $request, string $sender, MailSenders $senders): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $senders->forget(InboundMailSender::findByPublicId($sender) ?? abort(404), InboxAccess::userId($request));

        return response()->json(null, 204);
    }

    private function mail(Request $request): OtherMail
    {
        Gate::authorize('ws.useInbox');

        return new OtherMail($this->current->get(), InboxAccess::userId($request), InboxAccess::seesAll(), Gate::allows('ws.manageWorkspace'));
    }
}
