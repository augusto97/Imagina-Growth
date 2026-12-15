<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * Instagram Direct de una cuenta profesional vinculada a una página (M11, Fase 5),
 * por la API de Instagram con inicio de sesión de Facebook. `external_id` = ID de
 * la cuenta de Instagram; el remitente llega con su IGSID. Solo se responde dentro
 * de la ventana de 24 h: sin etiquetas (la bandeja muestra «ventana cerrada»)
 * **[verificar]** con la política vigente de Meta.
 */
final class MetaInstagramDriver extends MetaSocialDriver
{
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

    /** Instagram Direct corta el texto a 1.000 caracteres. */
    protected function maxText(): int
    {
        return 1000;
    }

    protected function maxTextLength(): int
    {
        return 1000;
    }

    public function supportsHumanAgentTag(): bool
    {
        return false;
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
        if (! is_scalar($linked) || (string) $linked !== $igId) {
            throw new RuntimeException(__('Esa cuenta de Instagram no está vinculada a la página. Revisa en Meta Business Suite que esté conectada a esta página y que la conexión tenga los permisos de Instagram.'));
        }

        return ['name' => is_string($username) && $username !== '' ? '@'.$username : 'Instagram', 'external_id' => $igId];
    }
}
