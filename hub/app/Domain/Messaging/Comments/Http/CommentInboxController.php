<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Http;

use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiDown;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Comments\Actions\CommentActions;
use App\Domain\Messaging\Comments\CommentDraft;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Queries\CommentInbox;
use App\Domain\Messaging\Comments\ReplyToComment;
use App\Domain\Messaging\Comments\Support\CommentActionFailed;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Comments\Support\IceBreakers;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Comentarios» (0.53.0, modulos.md M11): los comentarios de Instagram, Facebook y la página de LinkedIn (0.66.0) para
 * verlos, contestarlos en público, ocultarlos, escribirle por privado a quien comentó (una vez y hasta 7 días después, la
 * regla de Meta) y pedir un borrador a la IA. LinkedIn solo deja contestar en público: ocultar y el privado son 422. Todo con `ws.useInbox`. Activar los comentarios de una página y las preguntas sugeridas de una cuenta
 * son del canal: `ws.manageWorkspace`. Una falla de Meta es 422 con el motivo en palabras.
 */
final class CommentInboxController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly CommentInbox $inbox, private readonly RecordAuditLog $audit) {}

    /** GET inbox/comments?status=open|done|hidden|all&network=&account=&before= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CommentInbox::FILTERS)],
            'network' => ['nullable', Rule::in(SocialComment::NETWORKS)],
            'account' => ['nullable', 'string', 'max:40'],
            'before' => ['nullable', 'string', 'max:60'],
        ]);

        return response()->json($this->inbox->handle($this->current->id(), $filters));
    }

    /** POST inbox/comments/{smc}/reply {text}: contestar en público */
    public function reply(Request $request, string $comment, CommentActions $actions): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['text' => ['required', 'string', 'max:'.CommentActions::REPLY_MAX]]);
        $found = $this->find($comment);

        return $this->attempt(fn () => $actions->reply($found, (string) $data['text'], (string) $request->user()?->getKey()));
    }

    /** POST inbox/comments/{smc}/private {text}: escribirle por privado */
    public function private(Request $request, string $comment, ReplyToComment $replies): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['text' => ['required', 'string', 'max:'.CommentReplies::MESSAGE_MAX]]);
        $found = $this->find($comment);
        if (! CommentApi::canReplyPrivately($found->network)) {
            return response()->json(['message' => self::noPrivate($found), 'reason' => 'not_supported'], 422);
        }
        $result = $replies->manual($found, (string) $data['text'], (string) $request->user()?->getKey());
        if ($result['status'] !== 'sent') {
            return response()->json(['message' => match ($result['status']) {
                'already' => __('Ya le escribiste por privado a esta persona por este comentario: Meta deja un solo mensaje.'),
                'stale' => __('Pasaron más de :days días desde el comentario: Meta ya no deja escribirle por privado.', ['days' => CommentReplies::REPLY_DAYS]),
                'inactive' => __('La cuenta de este comentario ya no está conectada. Conéctala otra vez en Conexiones.'),
                default => $result['error'] ?? __('Meta no dejó enviar el mensaje.'),
            }, 'reason' => $result['status']], 422);
        }
        $this->audit->handle('inbox.comment_private_replied', $found, ['network' => $found->network], $found->workspace_id);

        return response()->json(['data' => $this->inbox->one($found->refresh())]);
    }

    /** POST inbox/comments/{smc}/hide {hidden} */
    public function hide(Request $request, string $comment, CommentActions $actions): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['hidden' => ['required', 'boolean']]);
        $found = $this->find($comment);

        return $this->attempt(fn () => $actions->hide($found, (bool) $data['hidden']));
    }

    /** POST inbox/comments/{smc}/status {status: open|done} */
    public function status(Request $request, string $comment, CommentActions $actions): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['status' => ['required', Rule::in([SocialComment::OPEN, SocialComment::DONE])]]);

        return response()->json(['data' => $this->inbox->one($actions->status($this->find($comment), (string) $data['status']))]);
    }

    /** POST inbox/comments/{smc}/draft {mode: public|private}: el borrador de la IA (no envía nada) */
    public function draft(Request $request, string $comment, CommentDraft $writer): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        Gate::authorize('ws.useAi');
        $data = $request->validate(['mode' => ['required', Rule::in(CommentDraft::MODES)]]);
        $found = $this->find($comment);
        if ($data['mode'] === 'private' && ! CommentApi::canReplyPrivately($found->network)) {
            return response()->json(['message' => self::noPrivate($found)], 422);
        }
        try {
            $text = $writer->write($found, (string) $data['mode']);
        } catch (AiUnavailable $e) {
            return AiDown::response($e, __('Mientras tanto, responde tu equipo.'));
        }
        if ($text === null) {
            return response()->json(['message' => __('La IA no encontró cómo responder sin inventar datos ni salirse de lo que elegiste. Escríbela a mano.')], 422);
        }

        return response()->json(['text' => $text, 'mode' => $data['mode']]);
    }

    /**
     * POST inbox/comments/{smc}/ai/dismiss {which: public|private|all}: descartar lo que la IA dejó para aprobar (0.65.0).
     * Sin propuestas, el comentario queda `dismissed` y sigue pendiente para responderlo a mano o marcarlo listo.
     */
    public function dismissAi(Request $request, string $comment): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['which' => ['required', Rule::in(['public', 'private', 'all'])]]);
        $found = $this->find($comment);
        $changes = [];
        if ($data['which'] !== 'private') {
            $changes['ai_public_draft'] = null;
        }
        if ($data['which'] !== 'public') {
            $changes['ai_private_draft'] = null;
        }
        $found->forceFill($changes);
        if ($found->ai_public_draft === null && $found->ai_private_draft === null && in_array($found->ai_status, ['review', 'team'], true)) {
            $found->ai_status = 'dismissed';
        }
        $found->save();
        $this->audit->handle('inbox.comment_ai_dismissed', $found, ['network' => $found->network, 'which' => $data['which']], $found->workspace_id);

        return response()->json(['data' => $this->inbox->one($found)]);
    }

    /** POST inbox/comments/accounts/{cha}/subscribe: que la página mande sus comentarios (Facebook; Instagram es de la app) */
    public function subscribe(string $account, DriverRegistry $drivers): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $found = $this->account($account);
        $driver = $drivers->for($found->provider);
        $pageId = $found->credential('page_id');
        $token = $found->credential('page_access_token');
        $error = ! $driver instanceof MetaSocialDriver || $pageId === null || $token === null
            ? __('Falta la página o el token en la cuenta. Vuelve a conectarla en Conexiones.')
            : ($found->provider === 'meta_messenger' ? $driver->subscribePage($pageId, $token, ['feed']) : null);
        if ($error !== null) {
            return response()->json(['message' => $error], 422);
        }
        $found->mergeConfig(['comments' => ['subscribed_at' => now()->toIso8601String()]]);
        $found->save();
        $this->audit->handle('channel.comments_subscribed', $found, ['provider' => $found->provider], $found->workspace_id);

        return response()->json(['data' => ['comments_since' => $found->config['comments']['subscribed_at'] ?? null]]);
    }

    /** GET channels/{cha}/ice-breakers */
    public function iceBreakers(string $channel, IceBreakers $breakers): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $found = $this->account($channel);
        try {
            $questions = $breakers->read($found);
        } catch (CommentActionFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['questions' => $questions, 'max' => IceBreakers::MAX, 'question_max' => IceBreakers::QUESTION_MAX]]);
    }

    /** PUT channels/{cha}/ice-breakers {questions: string[]} */
    public function saveIceBreakers(Request $request, string $channel, IceBreakers $breakers): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'questions' => ['present', 'array', 'max:'.IceBreakers::MAX],
            'questions.*' => ['nullable', 'string', 'max:'.IceBreakers::QUESTION_MAX],
        ]);
        $found = $this->account($channel);
        $questions = IceBreakers::normalize((array) $data['questions']);
        try {
            $breakers->save($found, $questions);
        } catch (CommentActionFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit->handle('channel.ice_breakers_saved', $found, ['questions' => count($questions)], $found->workspace_id);

        return response()->json(['data' => ['questions' => $questions, 'max' => IceBreakers::MAX, 'question_max' => IceBreakers::QUESTION_MAX]]);
    }

    /** @param callable(): SocialComment $action */
    private function attempt(callable $action): JsonResponse
    {
        try {
            $comment = $action();
        } catch (CommentActionFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->inbox->one($comment)]);
    }

    private static function noPrivate(SocialComment $comment): string
    {
        return __(':network no deja escribirle por privado a quien comentó. Contéstale en público.', ['network' => CommentApi::networkName($comment->network)]);
    }

    private function find(string $publicId): SocialComment
    {
        $comment = SocialComment::findByPublicId($publicId);
        abort_if($comment === null, 404);

        return $comment;
    }

    private function account(string $publicId): ChannelAccount
    {
        $account = ChannelAccount::findByPublicId($publicId);
        abort_if($account === null || ! in_array($account->provider, CommentReplies::PROVIDERS, true) || ! $account->isActive(), 404);

        return $account;
    }
}
