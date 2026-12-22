<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Comments\Support\CommentStore;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;

/**
 * Los comentarios del webhook de la app de Meta (0.32.0, C12; guardados para «Comentarios» desde la 0.53.0), ya verificado
 * con la firma de la app en `MetaWebhookController`: `feed` de una página (objeto `page`, `value.item = comment`) y
 * `comments` de una cuenta de Instagram (objeto `instagram`) **[verificar]** los campos con la app real.
 *
 * - Cada comentario de otra persona queda en `social_comments` de cada cuenta activa con ese `external_id`
 *   (`CommentStore`): `add` lo guarda, `edited` cambia el texto, `remove` lo marca borrado y `hide`/`unhide` lo ocultan.
 * - Lo que la propia página o cuenta responde a un comentario (desde Facebook, Instagram o desde aquí) lo marca
 *   contestado.
 * - Con un comentario nuevo se comparan las reglas de la palabra clave (`CommentReplies::match`) y se encola
 *   `ReplyToCommentJob`: nada de llamadas a Meta dentro del webhook. El texto nunca va al log.
 * - Con la IA encendida en la cuenta (`CommentAi`, 0.65.0), un comentario nuevo de primer nivel encola `AnswerCommentJob`
 *   unos segundos después, así la palabra clave va primero.
 */
final class MetaCommentWebhook
{
    public function __construct(private readonly CommentStore $store) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return int cuántas respuestas automáticas quedaron encoladas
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
                $comment = is_array($change) ? self::comment($object, $change, $entry) : null;
                if ($comment === null) {
                    continue;
                }
                $queued += $this->route($provider, $owner, $comment);
            }
        }

        return $queued;
    }

    /**
     * @param  array{verb: string, id: string, post: string, parent: string|null, from: string, name: string|null, text: string|null, at: string|null}  $comment
     */
    private function route(string $provider, string $owner, array $comment): int
    {
        $queued = 0;
        // En pausa se guardan igual (0.75.0); no se contestan solos (`AnswerComment`, `ReplyToComment`).
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', $provider)->where('external_id', $owner)->where('status', '!=', 'disconnected')->get();
        foreach ($accounts as $account) {
            if ($comment['from'] === $owner) {
                // La página o la cuenta contestó: el comentario de arriba queda contestado.
                if ($comment['verb'] === 'add' && $comment['parent'] !== null) {
                    $this->store->ownerReplied($account, $comment['parent'], $comment['id'], $comment['text']);
                }

                continue;
            }
            $stored = $this->store->apply($account, $comment);
            if ($comment['verb'] !== 'add' || $comment['text'] === null) {
                continue;
            }
            $settings = CommentReplies::of($account);
            $hit = $settings['enabled'] ? CommentReplies::match($comment['text'], $settings['rules']) : null;
            if ($hit !== null) {
                ReplyToCommentJob::dispatch($account->workspace_id, $account->id, $comment['id'], $comment['post'], $comment['from'], $hit['keyword'], $hit['message'], $comment['at']);
                $queued++;
            }
            if ($stored !== null && $stored->wasRecentlyCreated && $comment['parent'] === null && CommentAi::of($account)['enabled']) {
                // La IA lo atiende después de la palabra clave (0.65.0).
                AnswerCommentJob::dispatch($account->workspace_id, $stored->id)->delay(now()->addSeconds(CommentAi::DELAY_SECONDS));
            }
        }

        return $queued;
    }

    /**
     * @param  array<mixed>  $change
     * @param  array<mixed>  $entry
     * @return array{verb: string, id: string, post: string, parent: string|null, from: string, name: string|null, text: string|null, at: string|null}|null
     */
    private static function comment(string $object, array $change, array $entry): ?array
    {
        $value = is_array($change['value'] ?? null) ? $change['value'] : null;
        if ($value === null) {
            return null;
        }
        if ($object === 'page') {
            if (($change['field'] ?? null) !== 'feed' || ($value['item'] ?? null) !== 'comment') {
                return null;
            }
            $verb = $value['verb'] ?? null;
            $id = $value['comment_id'] ?? null;
            $post = $value['post_id'] ?? null;
            $text = $value['message'] ?? null;
            $time = $value['created_time'] ?? null;
            $name = $value['from']['name'] ?? null;
            // En Facebook el `parent_id` de un comentario de primer nivel es la publicación.
            $parent = isset($value['parent_id']) && $value['parent_id'] !== $post ? $value['parent_id'] : null;
        } else {
            if (($change['field'] ?? null) !== 'comments') {
                return null;
            }
            $verb = 'add';
            // Con inicio de sesión de Facebook el ID llega en `comment_id` (Instagram Webhooks, ejemplos «comments»); el
            // `id` de antes queda por si Meta lo sigue mandando (0.69.9).
            $id = $value['comment_id'] ?? $value['id'] ?? null;
            $post = $value['media']['id'] ?? null;
            $text = $value['text'] ?? null;
            $time = $entry['time'] ?? null;
            $name = $value['from']['username'] ?? null;
            $parent = $value['parent_id'] ?? null;
        }
        $from = $value['from']['id'] ?? null;
        if (! in_array($verb, CommentStore::VERBS, true) || ! is_scalar($id) || ! is_scalar($from)
            || preg_match('/^[0-9_]{1,80}$/', (string) $id) !== 1 || preg_match('/^\d{1,40}$/', (string) $from) !== 1) {
            return null;
        }
        // Un comentario nuevo puede venir sin texto (solo una foto o un sticker); una edición siempre trae el texto.
        if ($verb === 'edited' && ! is_string($text)) {
            return null;
        }
        $at = is_numeric($time) ? CarbonImmutable::createFromTimestamp((int) ((int) $time > 99_999_999_999 ? intdiv((int) $time, 1000) : $time)) : null;

        return [
            'verb' => (string) $verb, 'id' => (string) $id, 'post' => is_scalar($post) ? mb_substr((string) $post, 0, 80) : '',
            'parent' => is_scalar($parent) && preg_match('/^[0-9_]{1,80}$/', (string) $parent) === 1 ? (string) $parent : null,
            'from' => (string) $from, 'name' => is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 120) : null,
            'text' => is_string($text) ? mb_substr($text, 0, 2000) : null, 'at' => $at?->toIso8601String(),
        ];
    }
}
