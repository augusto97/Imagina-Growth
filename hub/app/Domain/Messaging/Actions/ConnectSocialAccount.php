<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Alta de una cuenta de Messenger o Instagram Direct (M11): comprueba la página (y la cuenta de Instagram
 * vinculada) con su token, evita que la misma página esté en dos espacios de trabajo y suscribe la app a sus
 * mensajes; si la suscripción falla, la cuenta queda activa con el aviso para hacerlo a mano. La usan la
 * conexión manual (SocialChannelController) y la de un clic (Conexiones → Meta).
 */
final class ConnectSocialAccount
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, string>  $config  page_id, page_access_token y, para Instagram, ig_user_id (vacío: la vinculada a la página)
     *
     * @throws ValidationException
     */
    public function handle(MetaSocialDriver $driver, Channel $channel, array $config, ?string $name, string $via, ?string $connectionId = null): ChannelAccount
    {
        try {
            $info = $driver->verify($config);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['page_access_token' => __('Meta no reconoció la cuenta con ese token: :msg', ['msg' => $e->getMessage()])]);
        }
        if (ChannelAccount::withoutWorkspaceScope()->where('provider', $driver->provider())->where('external_id', $info['external_id'])->where('status', '!=', 'disconnected')->where('workspace_id', '!=', $this->current->id())->exists()) {
            throw ValidationException::withMessages(['page_id' => __('Esa cuenta ya está conectada en otro negocio de Imagina Growth. Desconéctala allá y vuelve a intentarlo.')]);
        }
        if ($channel === Channel::Instagram) {
            $config['ig_user_id'] = $info['external_id'];
        }
        // La misma cuenta de antes, aunque se haya desconectado (0.77.0): conserva sus chats, sus reglas y sus ajustes.
        $existing = ChannelAccount::previous($driver->provider(), $info['external_id']);
        $subscribed = self::subscribe($driver, $config);
        $fresh = $config + ['connected_via' => $via] + $subscribed['config'];
        $attributes = [
            'workspace_id' => $this->current->id(),
            'channel' => $channel,
            'provider' => $driver->provider(),
            'display_name' => mb_substr($name ?? $existing->display_name ?? $info['name'], 0, 120),
            'config' => $existing?->reconnectedWith($fresh) ?? $fresh,
            'oauth_connection_id' => $connectionId,
            'external_id' => $info['external_id'],
            'identity' => $info['name'],
            'status' => 'active',
            'last_error' => $subscribed['problem'],
            'alert_state' => null,
            'alert_sent_at' => null,
            'is_default' => ! ChannelAccount::query()->where('channel', $channel->value)->where('is_default', true)->whereIn('status', ChannelAccount::CONNECTED)
                ->when($existing !== null, fn ($q) => $q->whereKeyNot($existing?->id))->exists(),
        ];
        $account = $existing ?? new ChannelAccount;
        $account->forceFill($attributes)->save();
        app(ChannelHealth::class)->retry($account); // Meta aceptó el token y la página (0.77.0)
        $this->audit->handle('channel.created', $account, ['provider' => $driver->provider(), 'via' => $via], $account->workspace_id);

        return $account;
    }

    /**
     * Suscribe la página y dice cómo queda la cuenta: el aviso en palabras si los mensajes no van a llegar (`problem`) y desde
     * cuándo llegan sus comentarios (`config`). La usan también «Comprobar conexión», «Cambiar token» y volver a conectar Meta
     * (0.77.0): el aviso solo se borra si la página quedó suscrita.
     *
     * La lista completa de la página (0.69.4): mensajes, comentarios (`feed`, 0.53.0) y `leadgen` de Meta Lead Ads, unida a
     * lo que ya tenía. Los comentarios y los mensajes de Instagram son de la app: Instagram solo necesita la página
     * suscrita, no los campos de Messenger (0.69.9, `pageFieldsNeeded`).
     *
     * @param  array<string, mixed>  $config
     * @return array{problem: string|null, config: array<string, mixed>}
     */
    public static function subscribe(MetaSocialDriver $driver, array $config): array
    {
        $error = $driver->subscribePage((string) ($config['page_id'] ?? ''), (string) ($config['page_access_token'] ?? ''), $driver->pageFieldsNeeded());
        if ($error === null) {
            return ['problem' => null, 'config' => ['comments' => is_array($config['comments'] ?? null) ? $config['comments'] : ['subscribed_at' => now()->toIso8601String()]]];
        }

        return ['config' => [], 'problem' => mb_substr(__('Lo que te escriban no va a llegar a la bandeja: no se pudo suscribir la app a los mensajes de la página (:msg). Vuelve a conectarla con todos los permisos; si sigue igual, quien administra la app de Meta puede suscribirla en Webhooks → :object.', ['msg' => $error, 'object' => $driver->webhookObject()]), 0, 500)];
    }
}
