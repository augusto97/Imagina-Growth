<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * Instagram Direct de una cuenta profesional vinculada a una página (M11, Fase 5),
 * por la API de Instagram con inicio de sesión de Facebook. `external_id` = ID de
 * la cuenta de Instagram; el remitente llega con su IGSID. Dentro de la ventana de 24 h se responde libre y, desde la
 * 0.69.9, como en Messenger, después solo una persona del equipo puede responder con `HUMAN_AGENT`, hasta 7 días
 * después del último mensaje del cliente (nunca la IA): «If a human agent needs more time to respond, you can add a tag
 * to your response» (Instagram Messaging, Overview). La app necesita la función «Human Agent» aprobada por Meta.
 *
 * El texto se mide en bytes de UTF-8 (no en caracteres): las tildes y los emojis ocupan más de uno.
 */
final class MetaInstagramDriver extends MetaSocialDriver
{
    /**
     * Bytes que admite el texto de un mensaje de Instagram Direct: menos de 1.000. La misma página de Meta dice «1,000
     * bytes or less» y «less than 1,000 characters»; con 999 se cumplen las dos.
     */
    public const MAX_TEXT_BYTES = 999;

    public function provider(): string
    {
        return 'meta_instagram';
    }

    public function webhookObject(): string
    {
        return 'instagram';
    }

    protected function identityType(): string
    {
        return 'instagram_igsid';
    }

    /** Instagram Direct admite menos de 1.000 bytes de texto. */
    protected function maxText(): int
    {
        return self::MAX_TEXT_BYTES;
    }

    protected function maxTextLength(): int
    {
        return self::MAX_TEXT_BYTES;
    }

    /** «Message text must be UTF-8 and be 1,000 bytes or less» (Instagram Messaging, Send a Message): se miden bytes. */
    protected function countsBytes(): bool
    {
        return true;
    }

    /** Recortado por bytes sin partir una letra ni un emoji (`mb_strcut` corta en el borde de un carácter UTF-8). */
    protected function fitText(string $text): string
    {
        return mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
    }

    public function supportsHumanAgentTag(): bool
    {
        return true;
    }

    public function pageFieldsNeeded(): array
    {
        return [];
    }

    /**
     * Instagram Direct recibe por URL imágenes (PNG o JPG, 8 MB), video (25 MB) y, desde diciembre de 2025, PDF (25 MB)
     * [verificar]. El audio no: la bandeja sube MP3 y OGG, que Instagram no toma (solo AAC, M4A, WAV y MP4).
     */
    protected function mediaTypes(): array
    {
        return ['image', 'video', 'document'];
    }

    public function profile(ChannelAccount $account, string $senderId): ?array
    {
        $token = $account->credential('page_access_token');
        if ($token === null) {
            return null;
        }
        try {
            $response = $this->graphGet($token, $senderId, ['fields' => 'name,username']);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $name = $response->json('name');
        $username = $response->json('username');
        $full = is_string($name) && trim($name) !== '' ? trim($name) : (is_string($username) && $username !== '' ? '@'.$username : null);
        if ($full === null) {
            return null;
        }
        $parts = explode(' ', $full, 2);

        return ['first_name' => $parts[0], 'last_name' => $parts[1] ?? null];
    }

    public function verify(array $config): array
    {
        $igId = (string) ($config['ig_user_id'] ?? '');
        $pageId = (string) ($config['page_id'] ?? '');
        $token = (string) ($config['page_access_token'] ?? '');
        $response = $this->page($token, $pageId, 'id,name,instagram_business_account{id,username}');
        if (! $response->successful() || ! is_scalar($response->json('id'))) {
            // Sin los permisos de Instagram, Meta puede rechazar el campo: se revisa la página sola (0.52.1).
            $response = $this->page($token, $pageId, 'id,name');
        }
        if (! $response->successful() || ! is_scalar($response->json('id'))) {
            throw new RuntimeException($this->errorMessage($response));
        }
        if ((string) $response->json('id') !== $pageId) {
            throw new RuntimeException(__('El token no pertenece a esa página.'));
        }
        $linked = $response->json('instagram_business_account.id');
        $username = $response->json('instagram_business_account.username');
        if (! is_scalar($linked) && $igId !== '') {
            // La página no deja leer su Instagram: se lee la cuenta con el mismo token (0.52.1).
            $account = $this->safeGet($token, $igId, ['fields' => 'id,username']);
            $linked = $account->successful() ? $account->json('id') : null;
            $username = $account->successful() ? $account->json('username') : null;
        }
        if ($igId === '' && ! is_scalar($linked)) {
            throw new RuntimeException(__('Esa página no tiene una cuenta de Instagram vinculada, o el token no deja verla. Vincúlala en Meta Business Suite, revisa los permisos de Instagram del token o escribe el ID de la cuenta.'));
        }
        if (! is_scalar($linked) || ($igId !== '' && (string) $linked !== $igId)) {
            throw new RuntimeException(__('Esa cuenta de Instagram no está vinculada a la página. Revisa en Meta Business Suite que esté conectada a esta página y que la conexión tenga los permisos de Instagram.'));
        }

        return ['name' => is_string($username) && $username !== '' ? '@'.$username : 'Instagram', 'external_id' => (string) $linked];
    }
}
