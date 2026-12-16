<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Actions;

use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\BaseApiException;
use App\Domain\ImaginaBase\Support\BaseClient;
use App\Support\Net\SafeUrl;

/**
 * El aviso de Base hacia Growth (0.64.0): uno por conexión, con `record.created`, `record.updated` y `record.deleted`
 * de las listas que algo traen de vuelta (un campo de ida y vuelta o «crear desde Base»). Sin ninguna, se borra. Base
 * firma cada aviso con el secreto que devuelve al crearlo (`config.webhook_secret`).
 *
 * Sin una dirección https pública del hub (`app.url`), Base no puede avisar: queda `unavailable` y solo funciona la ida.
 */
final class EnsureBaseWebhook
{
    public const EVENTS = ['record.created', 'record.updated', 'record.deleted'];

    public function handle(BaseConnection $connection): void
    {
        $lists = BaseSync::query()->where('connection_id', $connection->id)->where('enabled', true)->get()
            ->filter(fn (BaseSync $s) => $s->needsInbound())->pluck('list_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $client = BaseClient::for($connection);
        if ($lists === []) {
            $this->remove($connection, $client);

            return;
        }
        $url = self::url($connection);
        if (! str_starts_with($url, 'https://') && ! SafeUrl::allowsPrivate()) {
            $connection->forceFill(['webhook_status' => 'unavailable'])->save();

            return;
        }
        $body = ['name' => (string) __('imagina_base.webhook_name'), 'url' => $url, 'events' => self::EVENTS, 'list_ids' => $lists];
        try {
            if ($connection->webhook_id !== null && $connection->webhookSecret() !== null) {
                try {
                    $client->updateWebhook($connection->webhook_id, $body + ['active' => true]);
                    $connection->forceFill(['webhook_status' => 'active'])->save();

                    return;
                } catch (BaseApiException $e) {
                    if (! $e->isNotFound()) {
                        throw $e;
                    }
                }
            }
            $created = $client->createWebhook($body);
            $secret = $created['secret'] ?? null;
            if (! isset($created['id']) || ! is_string($secret) || $secret === '') {
                if (isset($created['id'])) {
                    $client->deleteWebhook((string) $created['id']);
                }
                throw new BaseApiException('unexpected_response', __('Imagina Base no devolvió el secreto del aviso.'));
            }
            $connection->forceFill([
                'webhook_id' => (string) $created['id'],
                'webhook_status' => 'active',
                'config' => array_merge($connection->config, ['webhook_secret' => $secret]),
            ])->save();
        } catch (BaseApiException $e) {
            $connection->forceFill(['webhook_status' => 'failed', 'last_error' => mb_substr($e->words(), 0, 255)])->save();
        }
    }

    /** Quita el aviso en Base (si se puede) y lo olvida aquí. */
    public function remove(BaseConnection $connection, ?BaseClient $client = null): void
    {
        if ($connection->webhook_id !== null) {
            try {
                ($client ?? BaseClient::for($connection))->deleteWebhook($connection->webhook_id);
            } catch (BaseApiException) {
                // Si Base no responde, el aviso queda allá: al llegar, la ruta responde 410 y Base lo borra solo.
            }
        }
        $config = $connection->config;
        unset($config['webhook_secret']);
        $connection->forceFill(['webhook_id' => null, 'webhook_status' => null, 'config' => $config])->save();
    }

    public static function url(BaseConnection $connection): string
    {
        return rtrim((string) config('app.url'), '/').'/webhooks/imagina-base/'.$connection->publicId();
    }
}
