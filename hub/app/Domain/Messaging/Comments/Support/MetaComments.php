<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * **La** API de Meta para los comentarios de «Comentarios» (0.53.0), con el token de la página guardado en la cuenta
 * (`Authorization: Bearer`, nunca en la URL ni en el log) **[verificar]** con la app real:
 *
 * - **Contestar en público:** Facebook `POST /{comment-id}/comments {message}` (permiso `pages_manage_engagement`);
 *   Instagram `POST /{ig-comment-id}/replies {message}` (`instagram_manage_comments`). Devuelven `{id}`.
 * - **Ocultar o mostrar:** Facebook `POST /{comment-id} {is_hidden}`; Instagram `POST /{ig-comment-id} {hide}`.
 * - **La publicación:** Facebook `GET /{post-id}?fields=permalink_url,message,full_picture`; Instagram
 *   `GET /{ig-media-id}?fields=permalink,caption,media_type,media_url,thumbnail_url`. Solo lo público, que es del negocio.
 *
 * Una falla es `CommentActionFailed` con el motivo en palabras (el de Meta si lo trae).
 */
final class MetaComments
{
    public const REPLY_MAX = 2000;

    /** Lo que se guarda del texto de la publicación: en 1.000 letras (0.86.0; antes 280) cabe el precio que va al final. */
    public const POST_TEXT_MAX = 1000;

    /** @return string el ID de la respuesta en Meta */
    public function reply(ChannelAccount $account, string $commentId, string $text): string
    {
        $edge = self::network($account) === 'instagram' ? 'replies' : 'comments';
        $response = $this->call($account, 'post', $commentId.'/'.$edge, ['message' => mb_substr(trim($text), 0, self::REPLY_MAX)]);
        $id = $response->json('id');
        if (! is_scalar($id) || (string) $id === '') {
            throw new CommentActionFailed(__('Meta no devolvió la respuesta. Revisa en Facebook o Instagram si quedó publicada.'));
        }

        return (string) $id;
    }

    public function hide(ChannelAccount $account, string $commentId, bool $hidden): void
    {
        $field = self::network($account) === 'instagram' ? 'hide' : 'is_hidden';
        $response = $this->call($account, 'post', $commentId, [$field => $hidden]);
        if ($response->json('success') === false) {
            throw new CommentActionFailed(__('Meta no dejó cambiar el comentario.'));
        }
    }

    /**
     * Lo público de la publicación, o null si Meta no la deja leer.
     *
     * @return array{url: string|null, text: string|null, image: string|null}|null
     */
    public function post(ChannelAccount $account, string $postId): ?array
    {
        $instagram = self::network($account) === 'instagram';
        try {
            $response = $this->call($account, 'get', $postId, ['fields' => $instagram
                ? 'permalink,caption,media_type,media_url,thumbnail_url' : 'permalink_url,message,full_picture']);
        } catch (CommentActionFailed) {
            return null;
        }
        $url = $response->json($instagram ? 'permalink' : 'permalink_url');
        $text = $response->json($instagram ? 'caption' : 'message');
        $image = $instagram ? ($response->json('media_type') === 'VIDEO' ? $response->json('thumbnail_url') : $response->json('media_url')) : $response->json('full_picture');

        return [
            'url' => self::https($url),
            'text' => is_string($text) && trim($text) !== '' ? mb_substr(trim($text), 0, self::POST_TEXT_MAX) : null,
            'image' => self::https($image),
        ];
    }

    public static function network(ChannelAccount $account): string
    {
        return $account->provider === 'meta_instagram' ? 'instagram' : 'facebook';
    }

    /** @param array<string, mixed> $body */
    private function call(ChannelAccount $account, string $method, string $path, array $body): Response
    {
        $token = $account->credential('page_access_token');
        if ($token === null) {
            throw new CommentActionFailed(__('Falta el token de la página en la cuenta. Vuelve a conectarla en Conexiones.'));
        }
        try {
            $request = Http::withToken($token)->timeout(15)->acceptJson();
            $response = $method === 'get' ? $request->get(self::url($path), $body) : $request->asForm()->post(self::url($path), array_map(
                fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $body));
        } catch (ConnectionException) {
            throw new CommentActionFailed(__('No pudimos comunicarnos con Meta. Vuelve a intentarlo en unos minutos.'));
        }
        if (! $response->successful()) {
            throw new CommentActionFailed(self::reason($response));
        }

        return $response;
    }

    private static function reason(Response $response): string
    {
        $code = $response->json('error.code');
        $message = $response->json('error.message');
        if (in_array((string) $code, ['10', '200', '190'], true) || $response->status() === 403) {
            return __('Meta no dio permiso para esto. Vuelve a conectar la cuenta en Conexiones y deja encendidos los permisos de comentarios: pages_manage_engagement (Facebook) o instagram_manage_comments (Instagram).');
        }
        if ((string) $code === '100') {
            return __('El comentario ya no está en Facebook o Instagram.');
        }

        return is_string($message) && $message !== '' ? mb_substr($message, 0, 300) : __('Meta respondió :status', ['status' => $response->status()]);
    }

    private static function https(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && mb_strlen($url) <= 2000 ? $url : null;
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }
}
