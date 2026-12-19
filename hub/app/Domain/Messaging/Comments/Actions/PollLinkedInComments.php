<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Actions;

use App\Domain\Messaging\Comments\AnswerCommentJob;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentActionFailed;
use App\Domain\Messaging\Comments\Support\CommentStore;
use App\Domain\Messaging\Comments\Support\LinkedInComments;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Trae los comentarios nuevos de la página de LinkedIn a «Comentarios» (0.66.0). LinkedIn avisa por webhook solo con el
 * ID de la app de desarrollador [verificar]; por eso se consulta cada 5 minutos (`igr:linkedin:comments`) la lista de
 * avisos de la página (`LinkedInComments::notifications`) desde el último punto (`config.comments.linkedin_cursor`) con
 * `OVERLAP_MINUTES` de traslapo: repetir un aviso no duplica (`CommentStore`, único por cuenta y comentario).
 *
 * - Comentario nuevo de otra persona: se lee (texto, autor, cuándo) y se guarda; si es de primer nivel, reciente
 *   (`AI_MAX_HOURS`) y la IA está encendida en la cuenta, encola `AnswerCommentJob` como el webhook de Meta.
 * - Lo que escribió la página: el comentario de arriba queda contestado (`CommentStore::ownerReplied`). Las respuestas
 *   que salieron de aquí ya están guardadas y no se vuelven a leer.
 * - Editado: se vuelve a leer el texto. Borrado: queda `removed`.
 *
 * La primera vez mira `FIRST_DAYS` atrás. Una falla de LinkedIn deja el punto donde estaba y la guarda en
 * `last_error` (lo ve «Comentarios»); una pasajera se reintenta en la cola. Un 429 (cupo de llamadas agotado; LinkedIn
 * lo reinicia a la medianoche UTC) pausa la página hasta `pausedUntil()` en `config.comments.linkedin_paused_until`
 * sin reintentar, para no gastar más llamadas. Nada del comentario va al log.
 */
final class PollLinkedInComments
{
    public const FIRST_DAYS = 7;

    public const OVERLAP_MINUTES = 10;

    /** LinkedIn guarda los avisos 60 días; se pide un poco menos. */
    public const MAX_DAYS = 59;

    /** La IA solo atiende comentarios de estas últimas horas (la primera consulta trae días de historia). */
    public const AI_MAX_HOURS = 24;

    public function __construct(private readonly LinkedInComments $api, private readonly CommentStore $store) {}

    /**
     * @return array{notices: int, stored: int, answered: int}
     *
     * @throws CommentActionFailed si la falla es pasajera (la cola reintenta)
     */
    public function handle(ChannelAccount $account): array
    {
        if (self::paused($account)) {
            return ['notices' => 0, 'stored' => 0, 'answered' => 0];
        }
        $startedAt = now()->getTimestampMs();
        $since = $this->since($account, $startedAt);
        try {
            $notices = $this->api->notifications($account, $since);
        } catch (CommentActionFailed $e) {
            $this->failed($account, $e);

            return ['notices' => 0, 'stored' => 0, 'answered' => 0];
        }

        $stored = 0;
        $queued = 0;
        $lastAt = $since;
        $orgUrn = LinkedInComments::orgUrn($account);
        foreach ($notices as $notice) {
            try {
                $result = $this->apply($account, $orgUrn, $notice);
            } catch (CommentActionFailed $e) {
                // Lo de antes queda guardado; el resto se vuelve a pedir en la próxima vuelta.
                $this->failed($account, $e, $lastAt);

                return ['notices' => count($notices), 'stored' => $stored, 'answered' => $queued];
            }
            $stored += $result['stored'];
            $queued += $result['queued'];
            $lastAt = max($lastAt, $notice['at']);
        }
        // Con la lista completa se sigue desde el inicio de esta vuelta; si LinkedIn cortó la lista, desde el último aviso.
        $full = count($notices) < LinkedInComments::PAGE_SIZE * LinkedInComments::MAX_PAGES;
        $this->advance($account, $full ? $startedAt : $lastAt);

        return ['notices' => count($notices), 'stored' => $stored, 'answered' => $queued];
    }

    /**
     * @param  array{action: string, post: string, comment: string, at: int}  $notice
     * @return array{stored: int, queued: int}
     */
    private function apply(ChannelAccount $account, string $orgUrn, array $notice): array
    {
        $none = ['stored' => 0, 'queued' => 0];
        $known = SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('external_id', $notice['comment'])->first();
        if ($notice['action'] === 'COMMENT_DELETE') {
            if ($known !== null) {
                $this->store->apply($account, self::row('remove', $notice['comment'], $notice['post'], null, (string) $known->author_id, null, null));
            }

            return $none;
        }
        if ($known !== null && $notice['action'] !== 'COMMENT_EDIT') {
            return $none;
        }
        if ($known === null && SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('reply_external_id', $notice['comment'])->exists()) {
            // Una respuesta que salió desde aquí.
            return $none;
        }
        $comment = $this->api->comment($account, $notice['post'], $notice['comment']);
        if ($comment === null) {
            return $none;
        }
        if ($comment['from'] === $orgUrn) {
            if ($comment['parent'] !== null) {
                $this->store->ownerReplied($account, $comment['parent'], $comment['id'], $comment['text']);
            }

            return $none;
        }
        if ($known !== null) {
            if ($comment['text'] !== null) {
                $this->store->apply($account, self::row('edited', $comment['id'], $notice['post'], $comment['parent'], $comment['from'], $comment['text'], $comment['at']));
            }

            return $none;
        }
        $saved = $this->store->apply($account, self::row('add', $comment['id'], $notice['post'], $comment['parent'], $comment['from'], $comment['text'], $comment['at']));
        if ($saved === null || ! $saved->wasRecentlyCreated) {
            return $none;
        }
        $queued = 0;
        if ($comment['parent'] === null && $saved->commented_at->gt(now()->subHours(self::AI_MAX_HOURS)) && CommentAi::of($account)['enabled']) {
            AnswerCommentJob::dispatch($account->workspace_id, $saved->id)->delay(now()->addSeconds(CommentAi::DELAY_SECONDS));
            $queued = 1;
        }

        return ['stored' => 1, 'queued' => $queued];
    }

    /**
     * @return array{verb: string, id: string, post: string, parent: string|null, from: string, name: string|null, text: string|null, at: string|null}
     */
    private static function row(string $verb, string $id, string $post, ?string $parent, string $from, ?string $text, ?string $at): array
    {
        return ['verb' => $verb, 'id' => $id, 'post' => $post, 'parent' => $parent, 'from' => $from, 'name' => null, 'text' => $text, 'at' => $at];
    }

    /** Desde cuándo pedir (milisegundos): el punto guardado con el traslapo, o la primera vez `FIRST_DAYS` atrás. */
    private function since(ChannelAccount $account, int $now): int
    {
        $floor = $now - self::MAX_DAYS * 86_400_000;
        $cursor = $account->config['comments']['linkedin_cursor'] ?? null;
        if (is_int($cursor) && $cursor > 0) {
            return max($floor, $cursor - self::OVERLAP_MINUTES * 60_000);
        }
        $first = $now - self::FIRST_DAYS * 86_400_000;

        return max($floor, $first);
    }

    private function advance(ChannelAccount $account, int $cursor): void
    {
        $account->refresh();
        $comments = (array) ($account->config['comments'] ?? []);
        $comments['linkedin_cursor'] = $cursor;
        $comments['checked_at'] = now()->toIso8601String();
        unset($comments['linkedin_paused_until']);
        $account->mergeConfig(['comments' => $comments]);
        $account->forceFill(['last_error' => null])->save();
    }

    /** La página está en pausa porque LinkedIn agotó el cupo de llamadas. */
    public static function paused(ChannelAccount $account): bool
    {
        $until = $account->config['comments']['linkedin_paused_until'] ?? null;

        return is_string($until) && strtotime($until) !== false && strtotime($until) > now()->getTimestamp();
    }

    /** Hasta cuándo se pausa tras un 429: 5 minutos después de la próxima medianoche UTC, cuando LinkedIn reinicia el cupo. */
    public static function pausedUntil(): CarbonImmutable
    {
        return now()->toImmutable()->utc()->addDay()->startOfDay()->addMinutes(5);
    }

    /** @throws CommentActionFailed si es pasajera */
    private function failed(ChannelAccount $account, CommentActionFailed $e, ?int $cursor = null): void
    {
        Log::info('igr.messaging.linkedin_comments_failed', ['account' => $account->id, 'temporary' => $e->temporary, 'rate_limited' => $e->rateLimited]);
        if ($cursor !== null) {
            $this->advance($account, $cursor);
        }
        if ($e->rateLimited) {
            $account->refresh();
            $comments = (array) ($account->config['comments'] ?? []);
            $comments['linkedin_paused_until'] = self::pausedUntil()->toIso8601String();
            $account->mergeConfig(['comments' => $comments]);
            $account->forceFill(['last_error' => (string) __('LinkedIn no deja más consultas hoy: la app llegó a su límite diario. Los comentarios se vuelven a revisar solos después de la medianoche UTC. Si pasa seguido, pide el nivel Standard de la Community Management API (el de desarrollo da 500 consultas al día).')])->save();

            return;
        }
        if ($e->temporary) {
            throw $e;
        }
        $account->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
    }
}
