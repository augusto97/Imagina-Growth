<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * **La** API de LinkedIn para los comentarios de la página (0.66.0, Community Management API, permisos
 * `r_organization_social_feed` y `w_organization_social_feed`), con el token de la conexión de LinkedIn (`LinkedInApi`:
 * `Authorization: Bearer`, nunca en la URL ni en el log) **[verificar]** con la app real:
 *
 * - **Qué pasó en la página:** `GET /rest/organizationalEntityNotifications?q=criteria&actions=List(COMMENT,…)
 *   &organizationalEntity={org}&timeRange.start={ms}` (hasta 60 días atrás). Cada aviso trae `action`, `sourcePost` y
 *   `generatedActivity` (la URN del comentario), sin el texto.
 *   https://learn.microsoft.com/linkedin/marketing/community-management/organizations/organization-social-action-notifications
 * - **El comentario:** `GET /rest/socialActions/{publicación}/comments/{id}` → `actor`, `message.text`, `created.time`,
 *   `parentComment`.
 * - **Contestar en público:** `POST /rest/socialActions/{comentario}/comments {actor: página, object: publicación,
 *   parentComment: comentario, message: {text}}`; el ID nuevo llega en `x-restli-id` o en `commentUrn`.
 *   https://learn.microsoft.com/linkedin/marketing/community-management/shares/comments-api
 * - **La publicación:** el enlace `https://www.linkedin.com/feed/update/{urn}/` y su texto con `GET /rest/posts/{urn}`.
 *
 * LinkedIn no deja ocultar un comentario ajeno ni escribirle por privado a quien comentó: solo se contesta en público.
 * Una falla es `CommentActionFailed` con el motivo en palabras.
 */
class LinkedInComments
{
    /** Lo más largo que se manda en una respuesta [verificar: LinkedIn no publica el tope de un comentario]. */
    public const REPLY_MAX = 1250;

    /** Las acciones de la página que importan aquí. */
    public const ACTIONS = ['COMMENT', 'ADMIN_COMMENT', 'COMMENT_EDIT', 'COMMENT_DELETE'];

    /** Avisos por página de la consulta y páginas por vuelta. */
    public const PAGE_SIZE = 50;

    public const MAX_PAGES = 4;

    public function __construct(private readonly LinkedInApi $api) {}

    /**
     * Los avisos de comentarios de la página desde `$since` (milisegundos), los más viejos primero.
     *
     * @return list<array{action: string, post: string, comment: string, at: int}>
     *
     * @throws CommentActionFailed
     */
    public function notifications(ChannelAccount $account, int $since): array
    {
        $connection = $this->connection($account);
        $out = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->send(fn () => $this->api->get($connection, 'organizationalEntityNotifications', [
                'q' => 'criteria',
                'actions' => 'List('.implode(',', self::ACTIONS).')',
                'organizationalEntity' => LinkedInApi::urn(self::orgUrn($account)),
                'timeRange.start' => $since,
                'start' => $page * self::PAGE_SIZE,
                'count' => self::PAGE_SIZE,
            ]));
            $elements = (array) $response->json('elements', []);
            foreach ($elements as $e) {
                $notice = is_array($e) ? self::notice($e) : null;
                if ($notice !== null) {
                    $out[] = $notice;
                }
            }
            if (count($elements) < self::PAGE_SIZE) {
                break;
            }
        }
        usort($out, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $out;
    }

    /**
     * El comentario (texto, quién, cuándo y a qué responde), o null si ya no está.
     *
     * @return array{id: string, from: string, text: string|null, at: string|null, parent: string|null}|null
     *
     * @throws CommentActionFailed
     */
    public function comment(ChannelAccount $account, string $postUrn, string $commentUrn): ?array
    {
        $id = self::commentId($commentUrn);
        if ($id === null) {
            return null;
        }
        $connection = $this->connection($account);
        $response = $this->sendOrMissing(fn () => $this->api->get($connection, 'socialActions/'.LinkedInApi::urn($postUrn).'/comments/'.rawurlencode($id)));
        if ($response === null) {
            return null;
        }
        $actor = $response->json('actor');
        $text = $response->json('message.text');
        $time = $response->json('created.time');
        $parent = $response->json('parentComment');
        if (! is_string($actor) || ! self::isActor($actor)) {
            return null;
        }

        return [
            'id' => $commentUrn,
            'from' => $actor,
            'text' => is_string($text) ? mb_substr($text, 0, 2000) : null,
            'at' => is_numeric($time) ? CarbonImmutable::createFromTimestampMs((int) $time)->toIso8601String() : null,
            'parent' => is_string($parent) && self::isComment($parent) ? $parent : null,
        ];
    }

    /**
     * Contesta en público como la página.
     *
     * @return string la URN (o el ID) de la respuesta
     *
     * @throws CommentActionFailed
     */
    public function reply(ChannelAccount $account, string $commentUrn, ?string $postUrn, string $text): string
    {
        if ($postUrn === null || ! self::isPost($postUrn)) {
            throw new CommentActionFailed(__('No sabemos en qué publicación está este comentario. Respóndelo desde LinkedIn.'));
        }
        $connection = $this->connection($account);
        $response = $this->send(fn () => $this->api->post($connection, 'socialActions/'.LinkedInApi::urn($commentUrn).'/comments', [
            'actor' => self::orgUrn($account),
            'object' => $postUrn,
            'parentComment' => $commentUrn,
            'message' => ['text' => mb_substr(trim($text), 0, self::REPLY_MAX)],
        ]));
        $id = $response->header('x-restli-id');
        $id = $id !== '' ? $id : $response->json('commentUrn') ?? $response->json('id');
        if (! is_scalar($id) || (string) $id === '') {
            throw new CommentActionFailed(__('LinkedIn no devolvió la respuesta. Revisa en LinkedIn si quedó publicada.'));
        }
        $id = (string) $id;
        // Solo el número: la URN completa, la misma que traerá el aviso (así la consulta no la toma por un comentario nuevo).
        if (ctype_digit($id) && preg_match('/^urn:li:comment:\((urn:li:[A-Za-z]+:\d{1,30}),\d{1,30}\)$/', $commentUrn, $m) === 1) {
            $id = "urn:li:comment:({$m[1]},{$id})";
        }

        return mb_substr($id, 0, 160);
    }

    /**
     * Lo público de la publicación: el enlace siempre y el texto si LinkedIn lo deja leer.
     *
     * @return array{url: string|null, text: string|null, image: string|null}|null
     */
    public function post(ChannelAccount $account, string $postUrn): ?array
    {
        if (! self::isPost($postUrn)) {
            return null;
        }
        $text = null;
        // La API de publicaciones solo lee `share` y `ugcPost`; con una `activity` queda el enlace, sin gastar la llamada.
        if (! self::readablePost($postUrn)) {
            return ['url' => self::postUrl($postUrn), 'text' => null, 'image' => null];
        }
        try {
            $response = $this->sendOrMissing(fn () => $this->api->get($this->connection($account), 'posts/'.LinkedInApi::urn($postUrn)));
            $commentary = $response?->json('commentary');
            $text = is_string($commentary) && trim($commentary) !== '' ? mb_substr(trim($commentary), 0, MetaComments::POST_TEXT_MAX) : null;
        } catch (CommentActionFailed) {
            // Sin el texto, el comentario se muestra con el enlace.
        }

        return ['url' => self::postUrl($postUrn), 'text' => $text, 'image' => null];
    }

    /** `urn:li:organization:{id}` de la página de la cuenta. */
    public static function orgUrn(ChannelAccount $account): string
    {
        return 'urn:li:organization:'.$account->external_id;
    }

    public static function postUrl(string $postUrn): string
    {
        return 'https://www.linkedin.com/feed/update/'.$postUrn.'/';
    }

    /** El ID del comentario dentro de su URN (`urn:li:comment:(urn:li:activity:1,2)` → `2`). */
    public static function commentId(string $commentUrn): ?string
    {
        return preg_match('/^urn:li:comment:\((urn:li:[A-Za-z]+:\d{1,30}),(\d{1,30})\)$/', $commentUrn, $m) === 1 ? $m[2] : null;
    }

    public static function isComment(string $urn): bool
    {
        return strlen($urn) <= 160 && self::commentId($urn) !== null;
    }

    public static function isPost(string $urn): bool
    {
        return preg_match('/^urn:li:(share|ugcPost|activity):\d{1,30}$/', $urn) === 1;
    }

    /** La publicación se puede leer con `GET /rest/posts/{urn}` (solo `share` y `ugcPost`). */
    public static function readablePost(string $urn): bool
    {
        return preg_match('/^urn:li:(share|ugcPost):\d{1,30}$/', $urn) === 1;
    }

    /** Una persona o una página (`urn:li:person:…`, `urn:li:organization:…`). */
    public static function isActor(string $urn): bool
    {
        return preg_match('/^urn:li:(person|member|organization):[A-Za-z0-9_-]{1,60}$/', $urn) === 1;
    }

    /**
     * @param  array<mixed>  $e
     * @return array{action: string, post: string, comment: string, at: int}|null
     */
    private static function notice(array $e): ?array
    {
        $action = $e['action'] ?? null;
        $post = $e['sourcePost'] ?? null;
        $comment = $e['generatedActivity'] ?? null;
        $at = $e['lastModifiedAt'] ?? null;
        if (! in_array($action, self::ACTIONS, true) || ! is_string($post) || ! self::isPost($post) || ! is_string($comment) || ! self::isComment($comment)) {
            return null;
        }

        return ['action' => (string) $action, 'post' => $post, 'comment' => $comment, 'at' => is_numeric($at) ? (int) $at : 0];
    }

    /** @throws CommentActionFailed */
    private function connection(ChannelAccount $account): OAuthConnection
    {
        $connection = $account->oauth_connection_id !== null ? OAuthConnection::withoutWorkspaceScope()->find($account->oauth_connection_id) : null;
        if ($connection === null || ! $connection->isActive() || $connection->workspace_id !== $account->workspace_id) {
            throw new CommentActionFailed(__('LinkedIn ya no está conectado. Conéctalo otra vez en Conexiones.'));
        }

        return $connection;
    }

    /**
     * @param  callable(): Response  $call
     *
     * @throws CommentActionFailed
     */
    private function send(callable $call): Response
    {
        $response = $this->sendOrMissing($call);
        if ($response === null) {
            throw new CommentActionFailed(__('LinkedIn ya no tiene ese comentario o esa publicación.'));
        }

        return $response;
    }

    /**
     * La respuesta, o null si LinkedIn dice que ya no existe (404).
     *
     * @param  callable(): Response  $call
     *
     * @throws CommentActionFailed
     */
    private function sendOrMissing(callable $call): ?Response
    {
        try {
            $response = $call();
        } catch (ConnectionError $e) {
            throw new CommentActionFailed($e->getMessage(), ! $e->permanent);
        }
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            $limited = $response->status() === 429;
            throw new CommentActionFailed(LinkedInApi::message($response), $limited || $response->serverError(), $limited);
        }

        return $response;
    }
}
