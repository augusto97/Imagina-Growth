<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Actions;

use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentActionFailed;
use App\Domain\Messaging\Comments\Support\MetaComments;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Lo que una persona del equipo hace con un comentario en «Comentarios» (0.53.0): contestarlo en público, ocultarlo o
 * mostrarlo y marcarlo atendido o pendiente. Contestar y ocultar pasan por Meta (`MetaComments`) antes de guardar: si Meta
 * no deja, no cambia nada y `CommentActionFailed` dice por qué. Auditoría `inbox.comment_replied` e `inbox.comment_hidden`
 * (la red y el ID público, nunca los textos).
 */
final class CommentActions
{
    public const REPLY_MAX = 1000;

    public function __construct(private readonly MetaComments $meta, private readonly RecordAuditLog $audit) {}

    /** @throws CommentActionFailed */
    public function reply(SocialComment $comment, string $text, string $userId): SocialComment
    {
        if ($comment->status === SocialComment::REMOVED) {
            throw new CommentActionFailed(__('El comentario ya no está en Facebook o Instagram.'));
        }
        $account = $this->account($comment);
        $text = mb_substr(trim($text), 0, self::REPLY_MAX);
        $replyId = $this->meta->reply($account, $comment->external_id, $text);
        $comment->forceFill([
            'reply_body' => $text, 'reply_external_id' => $replyId, 'replied_by' => $userId, 'replied_at' => now(), 'reply_by_ai' => false,
            // Si la IA dejó un mensaje privado por aprobar, el comentario sigue pendiente hasta que se resuelva.
            'status' => $comment->ai_private_draft !== null ? $comment->status : SocialComment::DONE,
        ] + $comment->aiAfterTeamReply('public'))->save();
        $this->audit->handle('inbox.comment_replied', $comment, ['network' => $comment->network], $comment->workspace_id);

        return $comment;
    }

    /** @throws CommentActionFailed */
    public function hide(SocialComment $comment, bool $hidden): SocialComment
    {
        if ($comment->status === SocialComment::REMOVED) {
            throw new CommentActionFailed(__('El comentario ya no está en Facebook o Instagram.'));
        }
        if ($comment->hidden === $hidden) {
            return $comment;
        }
        $this->meta->hide($this->account($comment), $comment->external_id, $hidden);
        $comment->forceFill(['hidden' => $hidden])->save();
        $this->audit->handle('inbox.comment_hidden', $comment, ['network' => $comment->network, 'hidden' => $hidden], $comment->workspace_id);

        return $comment;
    }

    /** Atendido o pendiente; un comentario borrado en la red queda así. */
    public function status(SocialComment $comment, string $status): SocialComment
    {
        if ($comment->status !== SocialComment::REMOVED && in_array($status, [SocialComment::OPEN, SocialComment::DONE], true)) {
            $comment->forceFill(['status' => $status])->save();
        }

        return $comment;
    }

    private function account(SocialComment $comment): ChannelAccount
    {
        $account = ChannelAccount::query()->find($comment->channel_account_id);
        if ($account === null || ! $account->isActive()) {
            throw new CommentActionFailed(__('La cuenta de este comentario ya no está conectada. Conéctala otra vez en Conexiones.'));
        }

        return $account;
    }
}
