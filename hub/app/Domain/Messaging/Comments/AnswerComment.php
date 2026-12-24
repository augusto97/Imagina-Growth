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
 * 4. `DecideComment` (la misma función de «Pruébala», 0.86.0) entiende el comentario, escribe los textos con la voz del
 *    negocio y dice qué sale solo, qué espera y qué va al equipo. Aquí solo se cumple: primero el privado y después el
 *    público; si Meta no deja, lo que faltaba queda propuesto para el equipo (`meta`).
 *
 * Nada de lo que escribe la IA ni el comentario va al log: solo el código de la falla de Meta.
 *
 * @phpstan-import-type Settings from CommentAi
 */
final class AnswerComment
{
    public const WORKING = 'working';

    public function __construct(
        private readonly DecideComment $decide,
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
     * @param  Settings  $settings
     * @return array{0: string, 1: string|null, 2: array<string, mixed>}
     */
    private function decide(SocialComment $comment, ChannelAccount $account, array $settings): array
    {
        $publicKey = self::publicKey($account, $comment);
        $case = CommentCase::of($comment, CommentStyle::of($comment->workspace_id), $settings,
            publicOpen: ! Cache::has($publicKey),
            privateOpen: $comment->canReplyPrivately() && ! Cache::has(ReplyToComment::personKey($account, $comment->author_id, (string) $comment->post_id)));
        if (! $case->hasWork()) {
            return ['skipped', 'nothing', []];
        }
        if ($this->availability->blocked($comment->workspace_id)) {
            return ['skipped', 'unavailable', []];
        }
        if (! $this->withinHourlyCap($account)) {
            return ['skipped', 'limit', []];
        }

        $plan = $this->decide->handle($case);
        $changes = ['ai_intent' => $plan->intent, 'ai_topic' => $plan->topic];
        if ($plan->status === 'hidden') {
            try {
                $this->api->hide($account, $comment, true);
            } catch (CommentActionFailed) {
                return ['team', 'meta', $changes];
            }

            return ['hidden', $plan->reason, $changes + ['hidden' => true]];
        }
        // Lo que Meta no dejó mandar queda propuesto para el equipo.
        $drafts = ['ai_public_draft' => $plan->public, 'ai_private_draft' => $plan->private];
        if ($plan->sendPrivate) {
            $result = $this->replies->ai($comment, (string) $plan->private);
            if ($result['status'] !== 'sent') {
                Log::info('igr.messaging.comment_ai_private_failed', ['account' => $account->id, 'status' => $result['status']]);

                return ['team', 'meta', $changes + $drafts];
            }
            $comment->refresh();
            $drafts['ai_private_draft'] = null;
        }
        if ($plan->sendPublic) {
            try {
                $replyId = $this->api->reply($account, $comment, (string) $plan->public);
            } catch (CommentActionFailed) {
                return ['team', 'meta', $changes + $drafts];
            }
            Cache::put($publicKey, 1, now()->addHours(CommentAi::PUBLIC_PER_PERSON_HOURS));
            $changes += ['reply_body' => $plan->public, 'reply_external_id' => $replyId, 'replied_by' => null, 'replied_at' => now(), 'reply_by_ai' => true];
            $drafts['ai_public_draft'] = null;
        }
        if ($plan->status === 'answered') {
            $changes['status'] = SocialComment::DONE;
        }

        return [$plan->status, $plan->reason, $changes + $drafts];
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
