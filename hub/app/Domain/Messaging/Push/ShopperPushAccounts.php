<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use App\Domain\Messaging\Channels\Drivers\WebPushDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Minishlink\WebPush\VAPID;

/**
 * La cuenta de los avisos del navegador de cada sitio (0.57.0, modulos.md M07): `channel = push`, `provider = web_push`,
 * `external_id` = el sitio. Se crea la primera vez que hace falta (al pedir `widgets.json`, el config del plugin o la
 * primera suscripción) con **llaves VAPID propias del sitio**, así el abuso de un sitio no frena los avisos de los demás.
 * `config` (cifrado) = `{vapid: {public, private}, subject, rate_limited_at?}`; la llave privada nunca sale de aquí ni va
 * a un log. No va en Ajustes → Canales (`ChannelController`): se maneja desde «En tu web» → «Avisos del navegador».
 */
final class ShopperPushAccounts
{
    public static function find(Site $site): ?ChannelAccount
    {
        return ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)
            ->where('provider', WebPushDriver::PROVIDER)->where('external_id', $site->id)->orderBy('created_at')->first();
    }

    /** La cuenta activa del sitio, con sus llaves: la crea o la reactiva (un candado por sitio evita dos cuentas). */
    public static function for(Site $site): ChannelAccount
    {
        $existing = self::find($site);
        if ($existing !== null && $existing->isActive() && self::vapid($existing) !== null) {
            return $existing;
        }

        return Cache::lock('igr-push:account:'.$site->id, 10)->block(5, function () use ($site): ChannelAccount {
            $account = self::find($site);
            $config = $account !== null ? (array) ($account->config ?? []) : [];
            if (self::keysOf($config) === null) {
                $keys = VAPID::createVapidKeys();
                $config['vapid'] = ['public' => $keys['publicKey'], 'private' => $keys['privateKey']];
            }
            $config['subject'] = self::subject($site);
            $attributes = [
                'display_name' => mb_substr((string) ($site->host ?: $site->name), 0, 120),
                'identity' => mb_substr((string) ($site->host ?: $site->name), 0, 190),
                'status' => 'active',
                'last_error' => null,
                'config' => $config,
            ];
            if ($account !== null) {
                $account->forceFill($attributes)->save();

                return $account;
            }
            $account = new ChannelAccount;
            $account->forceFill($attributes + [
                'workspace_id' => $site->workspace_id,
                'channel' => Channel::Push,
                'provider' => WebPushDriver::PROVIDER,
                'external_id' => $site->id,
                'is_default' => false,
            ])->save();

            return $account;
        });
    }

    /** La llave pública VAPID del sitio (la que usa el navegador para suscribirse), o null si todavía no hay cuenta. */
    public static function publicKey(Site $site): ?string
    {
        $account = self::find($site);

        return $account === null ? null : (self::vapid($account)['publicKey'] ?? null);
    }

    /**
     * Lo que `minishlink/web-push` necesita para firmar (VAPID, RFC 8292).
     *
     * @return array{subject: string, publicKey: string, privateKey: string}|null
     */
    public static function vapid(ChannelAccount $account): ?array
    {
        $config = (array) ($account->config ?? []);
        $keys = self::keysOf($config);
        if ($keys === null) {
            return null;
        }
        $subject = is_string($config['subject'] ?? null) && $config['subject'] !== '' ? $config['subject'] : self::platformSubject();

        return ['subject' => $subject, 'publicKey' => $keys['public'], 'privateKey' => $keys['private']];
    }

    /** El navegador frenó los envíos de este sitio (429): queda anotado para la pantalla de ajustes. */
    public static function markRateLimited(ChannelAccount $account): void
    {
        $config = (array) ($account->config ?? []);
        $config['rate_limited_at'] = now()->toIso8601String();
        $account->forceFill(['config' => $config])->save();
    }

    /** La última vez que un servicio de push respondió 429 a alguno de los sitios del espacio de trabajo. */
    public static function rateLimitedAt(Workspace $workspace): ?string
    {
        $latest = null;
        foreach (ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('provider', WebPushDriver::PROVIDER)->get() as $account) {
            $at = ((array) ($account->config ?? []))['rate_limited_at'] ?? null;
            if (is_string($at) && ($latest === null || $at > $latest)) {
                $latest = $at;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{public: string, private: string}|null
     */
    private static function keysOf(array $config): ?array
    {
        $public = $config['vapid']['public'] ?? null;
        $private = $config['vapid']['private'] ?? null;

        return is_string($public) && $public !== '' && is_string($private) && $private !== '' ? ['public' => $public, 'private' => $private] : null;
    }

    /** `mailto:` del correo de contacto del negocio (Tu negocio) o, si no es un correo, el de la plataforma. */
    private static function subject(Site $site): string
    {
        $workspace = Workspace::query()->find($site->workspace_id);
        $contact = $workspace !== null ? trim(BusinessProfile::for($workspace)['contact']) : '';

        return filter_var($contact, FILTER_VALIDATE_EMAIL) !== false ? 'mailto:'.$contact : self::platformSubject();
    }

    private static function platformSubject(): string
    {
        $subject = (string) config('services.webpush.subject', 'mailto:soporte@imagina.cloud');

        return $subject !== '' ? $subject : 'mailto:soporte@imagina.cloud';
    }
}
