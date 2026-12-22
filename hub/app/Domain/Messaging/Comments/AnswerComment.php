<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Queries\CommentInbox;
use App\Domain\Messaging\Comments\Support\CommentActionFailed;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La IA responde los comentarios (0.65.0, modulos.md M11): lo que pasa con un comentario nuevo según los ajustes de su
 * cuenta (`CommentAi`). Corre en la cola `ai` (`AnswerCommentJob`), `CommentAi::DELAY_SECONDS` después de llegar, así la
 * regla de la palabra clave ya respondió por privado si tocaba.
 *
 * 1. Toma el comentario una sola vez (`ai_status` null → `working`) y solo si sigue abierto, sin ocultar, sin respuesta
 *    pública, de primer nivel, con texto y con la IA encendida en la cuenta.
 * 2. Decide qué se puede: en público (si no le respondió ya en público a esa persona en esa publicación en
 *    `PUBLIC_PER_PERSON_HOURS`) y por privado (la regla de Meta de una vez y hasta 7 días, la de una vez por persona y
 *    publicación y las intenciones de `CommentAi::privateIntents`). Sin nada que hacer, `skipped`.
 * 3. Sin IA disponible (`AiAvailability`) o pasado el tope por hora de la cuenta, `skipped` con el motivo.
 * 4. Una llamada (`CommentAnswer`) da la intención y los textos. Lo que pasa:
 *    - spam: con `hide_spam` se oculta en la red (`hidden`); si no, `skipped`.
 *    - queja: nunca sale sola; la respuesta queda propuesta para el equipo (`team`, `complaint`).
 *    - sin textos que no inventen (`numbers`) o si la IA no quiso (`refused`): para el equipo.
 *    - lo demás: primero el privado y después el público, cada uno solo (`auto`) o propuesto (`review`). Si el privado
 *      espera aprobación, el público que dice «te escribimos» también espera; si el privado falla en Meta, los dos quedan
 *      propuestos para el equipo (`meta`).
 *
 * Nada de lo que escribe la IA ni el comentario va al log: solo el código de la falla de Meta.
 */
final class AnswerComment
{
    public const WORKING = 'working';

    public function __construct(
        private readonly CommentAnswer $writer,
        private readonly CommentApi $api,
        private readonly ReplyToComment $replies,
        private readonly AiAvailability $availability,
    ) {}

    /** @return string|null lo que quedó (`SocialComment::AI_STATUSES`) o null si no le tocaba */
    public function handle(SocialComment $comment): ?string
    {
        $account = ChannelAccount::query()->find($comment->channel_account_id);
        $settings = $account !== null ? CommentAi::of($account) : null;
        if ($account === null || ! $account->isActive() || $settings === null || ! $settings['enabled'] || ! self::eligible($comment)) {
            return null;
        }
        $claimed = SocialComment::query()->whereKey($comment->id)->whereNull('ai_status')->update(['ai_status' => self::WORKING, 'ai_at' => now()]);
        if ($claimed !== 1) {
            return null;
        }
        $comment->refresh();
        try {
            [$status, $reason, $changes] = $this->decide($comment, $account, $settings);
        } catch (AiUnavailable) {
            [$status, $reason, $changes] = ['skipped', 'unavailable', []];
        } catch (Throwable $e) {
            // Se suelta para que el reintento del trabajo lo vuelva a tomar.
            SocialComment::query()->whereKey($comment->id)->where('ai_status', self::WORKING)->update(['ai_status' => null]);

            throw $e;
        }
        if (in_array($status, CommentInbox::REVIEW, true) && $comment->status !== SocialComment::REMOVED) {
            // Espera a una persona: sigue en los pendientes aunque ya haya salido el privado.
            $changes['status'] = SocialComment::OPEN;
        }
        $comment->forceFill($changes + ['ai_status' => $status, 'ai_reason' => $reason, 'ai_at' => now()])->save();
        if (in_array($status, CommentInbox::REVIEW, true) && $comment->status === SocialComment::OPEN) {
            CommentAlerts::queue($comment->workspace_id); // el equipo se entera, en un solo aviso (0.78.0)
        }

        return $status;
    }

    /** ¿Es un comentario que la IA atiende? Nuevo, abierto, sin ocultar, sin respuesta pública, de primer nivel y con texto. */
    public static function eligible(SocialComment $comment): bool
    {
        return $comment->ai_status === null && $comment->status === SocialComment::OPEN && ! $comment->hidden && $comment->replied_at === null
            && $comment->parent_external_id === null && trim((string) $comment->body) !== '';
    }

    /**
     * @param  array{enabled: bool, public: string, private: string, private_scope: string, private_intents: list<string>, private_keywords: list<string>, hide_spam: bool, instructions: string}  $settings
     * @return array{0: string, 1: string|null, 2: array<string, mixed>}
     */
    private function decide(SocialComment $comment, ChannelAccount $account, array $settings): array
    {
        $text = trim((string) $comment->body);
        $privateSent = $comment->private_replied_at !== null;
        $canPrivate = ! $privateSent && $comment->canReplyPrivately()
            && ! Cache::has(ReplyToComment::personKey($account, $comment->author_id, (string) $comment->post_id));
        $privateIntents = $canPrivate ? CommentAi::privateIntents($settings, $text) : [];
        $publicKey = self::publicKey($account, $comment);
        $public = $settings['public'] !== 'off' && ! Cache::has($publicKey);
        if (! $public && $privateIntents === [] && ! $settings['hide_spam']) {
            return ['skipped', 'nothing', []];
        }
        if ($this->availability->blocked($comment->workspace_id)) {
            return ['skipped', 'unavailable', []];
        }
        if (! $this->withinHourlyCap($account)) {
            return ['skipped', 'limit', []];
        }

        $answer = $this->writer->write($comment, $public, $privateIntents, $privateSent, $settings['instructions']);
        $intent = $answer['intent'];
        $base = ['ai_intent' => $intent];
        if ($answer['problem'] !== null) {
            return ['team', $answer['problem'], $base];
        }
        if ($intent === 'spam') {
            if (! $settings['hide_spam']) {
                return ['skipped', 'spam', $base];
            }
            try {
                $this->api->hide($account, $comment, true);
            } catch (CommentActionFailed) {
                return ['team', 'meta', $base];
            }

            return ['hidden', 'spam', $base + ['hidden' => true]];
        }
        $publicText = $answer['public'];
        $privateText = $answer['private'] !== null && CommentAi::wantsPrivate($settings, $intent, $text) ? $answer['private'] : null;
        if ($intent === 'complaint') {
            return ['team', 'complaint', $base + ['ai_public_draft' => $publicText, 'ai_private_draft' => $privateText]];
        }
        if ($publicText === null && $privateText === null) {
            return ['skipped', 'nothing', $base];
        }

        $drafts = ['ai_public_draft' => null, 'ai_private_draft' => null];
        $sent = false;
        if ($privateText !== null) {
            if ($settings['private'] === 'auto') {
                $result = $this->replies->ai($comment, $privateText);
                if ($result['status'] !== 'sent') {
                    Log::info('igr.messaging.comment_ai_private_failed', ['account' => $account->id, 'status' => $result['status']]);

                    return ['team', 'meta', $base + ['ai_public_draft' => $publicText, 'ai_private_draft' => $privateText]];
                }
                $comment->refresh();
                $sent = true;
            } else {
                $drafts['ai_private_draft'] = $privateText;
            }
        }
        $changes = $base;
        if ($publicText !== null) {
            // El público que dice «te escribimos por privado» espera si el privado espera.
            if ($settings['public'] === 'auto' && $drafts['ai_private_draft'] === null) {
                try {
                    $replyId = $this->api->reply($account, $comment, $publicText);
                    Cache::put($publicKey, 1, now()->addHours(CommentAi::PUBLIC_PER_PERSON_HOURS));
                    $changes += ['reply_body' => $publicText, 'reply_external_id' => $replyId, 'replied_by' => null, 'replied_at' => now(), 'reply_by_ai' => true];
                    $sent = true;
                } catch (CommentActionFailed) {
                    $drafts['ai_public_draft'] = $publicText;

                    return ['team', 'meta', $changes + $drafts];
                }
            } else {
                $drafts['ai_public_draft'] = $publicText;
            }
        }
        $changes += $drafts;
        $waiting = $drafts['ai_public_draft'] !== null || $drafts['ai_private_draft'] !== null;
        if ($sent && ! $waiting) {
            $changes['status'] = SocialComment::DONE;
        }

        return [$waiting ? 'review' : ($sent ? 'answered' : 'skipped'), null, $changes];
    }

    private function withinHourlyCap(ChannelAccount $account): bool
    {
        $key = "ws:{$account->workspace_id}:cmtai:{$account->id}:".now()->format('YmdH');
        Cache::add($key, 0, now()->addHours(2));

        return (int) Cache::increment($key) <= CommentAi::MAX_PER_HOUR;
    }

    private static function publicKey(ChannelAccount $account, SocialComment $comment): string
    {
        return "ws:{$account->workspace_id}:cmtaipub:{$account->id}:{$comment->author_id}:".sha1((string) $comment->post_id);
    }
}
