<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Actions\ConnectSocialAccount;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WabaSubscription;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * «Cambiar token» de una conexión de Meta hecha a mano (0.77.0): el token vence o se borra y antes había que desconectar el
 * canal para pegar otro. El nuevo se prueba con el mismo número o página antes de guardarlo (si Meta no lo acepta, queda el
 * de antes), va cifrado en `config` y nunca se devuelve ni se registra. Las de un clic se renuevan volviendo a conectar.
 */
final class ChannelTokenController
{
    public function __construct(private readonly DriverRegistry $drivers, private readonly MetaCloudDriver $meta, private readonly RecordAuditLog $audit) {}

    /** POST /api/w/{ws}/channels/{id}/token {access_token} */
    public function __invoke(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = ChannelAccount::findByPublicId($channel) ?? abort(404);
        abort_unless($account->usesPastedToken(), 422, __('Esta conexión no usa un token pegado a mano: vuelve a conectarla en Conexiones.'));
        $data = $request->validate(['access_token' => ['required', 'string', 'min:20', 'max:1000']]);
        $token = trim((string) $data['access_token']);
        $driver = $this->drivers->for($account->provider);
        try {
            $problem = $driver instanceof MetaSocialDriver ? $this->page($account, $driver, $token) : $this->number($account, $token);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['access_token' => __('Meta no aceptó ese token: :msg. Sigue guardado el de antes.', ['msg' => rtrim($e->getMessage(), '. ')])]);
        }
        $account->forceFill([
            'status' => $account->status === 'error' ? 'active' : $account->status,
            'last_error' => $problem !== null ? mb_substr($problem, 0, 500) : null,
        ])->save();
        $this->audit->handle('channel.token_changed', $account, ['provider' => $account->provider], $account->workspace_id);
        if ($account->provider === 'meta_cloud') {
            try {
                $this->meta->syncTemplates($account);
            } catch (RuntimeException) {
                // Las plantillas se pueden sincronizar después desde la tarjeta.
            }
        }

        return response()->json(['data' => ChannelAccountPresenter::present($account), 'warning' => $problem]);
    }

    /** Deja el token en la cuenta (sin guardar) si Meta lo acepta; devuelve el aviso si lo que escriban no va a llegar. */
    private function number(ChannelAccount $account, string $token): ?string
    {
        $account->mergeConfig(['access_token' => $token]);
        $info = $this->meta->phoneInfo($account);
        $account->forceFill(['quality_rating' => $info['quality_rating'], 'messaging_limit_tier' => $info['messaging_limit_tier'], 'identity' => $info['display_phone_number'] ?? $account->identity]);

        return WabaSubscription::problem(WabaSubscription::ensure((string) $account->credential('waba_id'), $token));
    }

    private function page(ChannelAccount $account, MetaSocialDriver $driver, string $token): ?string
    {
        // Como al conectar: si pegaron el del usuario del sistema, se cambia por el de la página.
        $account->mergeConfig(['page_access_token' => $driver->pageAccessToken($token, (string) $account->credential('page_id')) ?? $token]);
        $info = $driver->verify(array_map(fn ($v) => (string) $v, array_filter((array) $account->config, 'is_scalar')));
        $subscribed = ConnectSocialAccount::subscribe($driver, (array) $account->config);
        $account->mergeConfig($subscribed['config']);
        $account->forceFill(['identity' => $info['name']]);

        return $subscribed['problem'];
    }
}
