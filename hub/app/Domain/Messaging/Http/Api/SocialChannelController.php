<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Connections\Assets\MetaAssets;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Actions\ConnectSocialAccount;
use App\Domain\Messaging\Channels\Drivers\MetaInstagramDriver;
use App\Domain\Messaging\Channels\Drivers\MetaMessengerDriver;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Configuración → Canales: Messenger e Instagram Direct (M11, Fase 5). Conexión
 * manual con la misma app de Meta de WhatsApp: el ID de la página, su token de
 * acceso (permanente, de un usuario del sistema; si se pega el del usuario del
 * sistema, se cambia por el de la página) y, para Instagram, el ID de la cuenta
 * profesional vinculada. La de un clic (Conexiones → Meta) usa la misma
 * acción, ConnectSocialAccount, que comprueba, suscribe y guarda.
 */
final class SocialChannelController
{
    public function __construct(private readonly ConnectSocialAccount $connect) {}

    /** POST /api/w/{ws}/channels/messenger */
    public function messenger(Request $request, MetaMessengerDriver $driver): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'page_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'page_access_token' => ['required', 'string', 'min:20', 'max:1000'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->connect($driver, Channel::Messenger, ['page_id' => $data['page_id'], 'page_access_token' => $data['page_access_token']], $data['display_name'] ?? null);
    }

    /** POST /api/w/{ws}/channels/instagram */
    public function instagram(Request $request, MetaInstagramDriver $driver): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'page_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            // Opcional desde la 0.84.0: sin ella se toma la cuenta vinculada a la página (la dice Meta).
            'ig_user_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'page_access_token' => ['required', 'string', 'min:20', 'max:1000'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->connect($driver, Channel::Instagram, [
            'page_id' => $data['page_id'], 'ig_user_id' => (string) ($data['ig_user_id'] ?? ''), 'page_access_token' => $data['page_access_token'],
        ], $data['display_name'] ?? null);
    }

    /**
     * «Comprobar conexión» de Messenger e Instagram (la llama ChannelController::sync): revisa el token y la página y la
     * vuelve a suscribir (0.77.0). El aviso de la tarjeta solo se quita si quedó suscrita; con la conexión de un clic se
     * pide antes el token de la página otra vez, por si el guardado ya no sirve.
     */
    public static function check(ChannelAccount $account, MetaSocialDriver $driver): ChannelAccount
    {
        $connection = $account->linkedConnection();
        if ($connection !== null) {
            try {
                $account->mergeConfig(['page_access_token' => app(MetaAssets::class)->pageToken($connection, (string) $account->credential('page_id'))['access_token']]);
            } catch (ConnectionError) {
                // Se revisa con el que ya tenía.
            }
        }
        try {
            $info = $driver->verify(self::scalars($account));
        } catch (RuntimeException $e) {
            $message = $account->withAdvice($e->getMessage());
            $account->refresh()->forceFill(['last_error' => $message])->save();
            throw ValidationException::withMessages(['account' => $message]);
        }
        $subscribed = ConnectSocialAccount::subscribe($driver, (array) $account->config);
        $account->mergeConfig($subscribed['config']);
        $account->forceFill(['identity' => $info['name'], 'last_error' => $subscribed['problem'], 'status' => $account->status === 'error' ? 'active' : $account->status])->save();
        app(ChannelHealth::class)->retry($account); // Meta aceptó el token y la página (0.77.0)

        return $account;
    }

    /** @return array<string, string> */
    private static function scalars(ChannelAccount $account): array
    {
        return array_map(fn ($v) => (string) $v, array_filter((array) $account->config, 'is_scalar'));
    }

    /** @param array<string, string> $config */
    private function connect(MetaSocialDriver $driver, Channel $channel, array $config, ?string $name): JsonResponse
    {
        // Muchos pegan el token del usuario del sistema y no el de la página: se cambia por el de la página (0.52.1).
        $config['page_access_token'] = $driver->pageAccessToken($config['page_access_token'], $config['page_id']) ?? $config['page_access_token'];

        return response()->json(['data' => ChannelAccountPresenter::present($this->connect->handle($driver, $channel, $config, $name, 'manual'))], 201);
    }
}
