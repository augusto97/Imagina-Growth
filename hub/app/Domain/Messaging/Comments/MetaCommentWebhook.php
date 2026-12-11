<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;

/**
 * Los comentarios del webhook de la app de Meta (0.32.0, C12), ya verificado con la firma de la app en
 * `MetaWebhookController`: `feed` de una página (objeto `page`, `value.item = comment` y `verb = add`) y `comments` de una
 * cuenta de Instagram (objeto `instagram`) **[verificar]** los campos con la app real. Aquí solo se compara con las reglas
 * (`CommentReplies::match`) y se encola `ReplyToCommentJob`: nada de llamadas a Meta dentro del webhook. Los comentarios
 * de la propia página o cuenta se ignoran, y el texto del comentario no se guarda ni va al log.
 */
final class MetaCommentWebhook
{
    /**
     * @param  array<string, mixed>  $payload
     * @return int cuántas respuestas quedaron encoladas
     */
    public function handle(array $payload): int
    {
        $object = $payload['object'] ?? null;
        $provider = match ($object) {
            'page' => 'meta_messenger',
            'instagram' => 'meta_instagram',
            default => null,
        };
        if ($provider === null) {
            return 0;
        }
        $queued = 0;
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry) || ! is_scalar($entry['id'] ?? null)) {
                continue;
            }
            $owner = (string) $entry['id'];
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $comment = is_array($change) ? self::comment($object, $owner, $change, $entry) : null;
                if ($comment === null) {
                    continue;
                }
                $queued += $this->route($provider, $owner, $comment);
            }
        }

        return $queued;
    }

    /**
     * @param  array{id: string, post: string, from: string, text: string, at: string|null}  $comment
     */
    private function route(string $provider, string $owner, array $comment): int
    {
        $queued = 0;
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', $provider)->where('external_id', $owner)->where('status', 'active')->get();
        foreach ($accounts as $account) {
            $settings = CommentReplies::of($account);
            $hit = $settings['enabled'] ? CommentReplies::match($comment['text'], $settings['rules']) : null;
            if ($hit === null) {
                continue;
            }
            ReplyToCommentJob::dispatch($account->workspace_id, $account->id, $comment['id'], $comment['post'], $comment['from'], $hit['keyword'], $hit['message'], $comment['at']);
            $queued++;
        }

        return $queued;
    }

    /**
     * @param  array<mixed>  $change
     * @param  array<mixed>  $entry
     * @return array{id: string, post: string, from: string, text: string, at: string|null}|null
     */
    private static function comment(string $object, string $owner, array $change, array $entry): ?array
    {
        $value = is_array($change['value'] ?? null) ? $change['value'] : null;
        if ($value === null) {
            return null;
        }
        if ($object === 'page') {
            if (($change['field'] ?? null) !== 'feed' || ($value['item'] ?? null) !== 'comment' || ($value['verb'] ?? null) !== 'add') {
                return null;
            }
            $id = $value['comment_id'] ?? null;
            $post = $value['post_id'] ?? null;
            $text = $value['message'] ?? null;
            $time = $value['created_time'] ?? null;
        } else {
            if (($change['field'] ?? null) !== 'comments') {
                return null;
            }
            $id = $value['id'] ?? null;
            $post = $value['media']['id'] ?? null;
            $text = $value['text'] ?? null;
            $time = $entry['time'] ?? null;
        }
        $from = $value['from']['id'] ?? null;
        if (! is_scalar($id) || ! is_scalar($from) || ! is_string($text) || (string) $from === $owner
            || preg_match('/^[0-9_]{1,80}$/', (string) $id) !== 1 || preg_match('/^\d{1,40}$/', (string) $from) !== 1) {
            return null;
        }
        $at = is_numeric($time) ? CarbonImmutable::createFromTimestamp((int) ((int) $time > 99_999_999_999 ? intdiv((int) $time, 1000) : $time)) : null;

        return ['id' => (string) $id, 'post' => is_scalar($post) ? mb_substr((string) $post, 0, 80) : '', 'from' => (string) $from,
            'text' => mb_substr($text, 0, 2000), 'at' => $at?->toIso8601String()];
    }
}
