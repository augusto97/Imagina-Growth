<?php

declare(strict_types=1);

namespace App\Domain\Connections\Jobs;

use App\Domain\Capture\LeadAds\MetaLeadAds;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Assets\MetaAssets;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Messaging\Actions\ConnectSocialAccount;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * El dueño volvió a conectar Meta (0.77.0): cada página de Messenger, cuenta de Instagram y página de formularios de
 * clientes potenciales que usa esa conexión toma su token nuevo y se vuelve a suscribir. Antes seguían con el de la
 * autorización anterior hasta elegirlas otra vez una por una. La que ya no quedó autorizada lo dice en su tarjeta, sin
 * apagarse: si su token de antes todavía sirve, sigue atendiendo.
 *
 * Las conectadas a mano no se tocan (su token se cambia en la tarjeta).
 */
final class RenewMetaPages implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 180];

    public function __construct(public string $workspaceIdValue, public string $connectionId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(MetaAssets $assets, DriverRegistry $drivers, MetaLeadAds $leadAds): void
    {
        $connection = OAuthConnection::query()->find($this->connectionId);
        if ($connection === null || $connection->status !== OAuthConnection::ACTIVE) {
            return;
        }
        $pages = [];
        $waiting = false;
        $page = function (string $id) use ($assets, $connection, &$pages, &$waiting): array|string|null {
            if (! array_key_exists($id, $pages)) {
                try {
                    $pages[$id] = $assets->pageToken($connection, $id);
                } catch (ConnectionError $e) {
                    $waiting = $waiting || $e->reason === 'provider';
                    $pages[$id] = $e->reason === 'provider' ? null : $e->getMessage();
                }
            }

            return $pages[$id];
        };

        $accounts = ChannelAccount::query()->where('oauth_connection_id', $connection->id)->whereIn('provider', ['meta_messenger', 'meta_instagram'])
            ->where('status', '!=', 'disconnected')->orderBy('id')->get();
        foreach ($accounts as $account) {
            $driver = $drivers->for($account->provider);
            $got = $page((string) $account->credential('page_id'));
            if ($got === null && $this->attempts() >= $this->tries) {
                $account->forceFill(['last_error' => __('Volviste a conectar Meta, pero no respondió al renovar esta página. Toca «Comprobar conexión».')])->save();
            }
            if ($got === null || ! $driver instanceof MetaSocialDriver) {
                continue; // Meta no respondió: se intenta otra vez
            }
            $this->account($account, $driver, $got);
        }
        foreach (LeadAdSource::query()->where('platform', LeadAdSource::META)->where('oauth_connection_id', $connection->id)->whereIn('status', ['active', 'error'])->orderBy('id')->get() as $source) {
            $got = $page((string) $source->external_id);
            if ($got === null) {
                continue;
            }
            $problem = is_string($got) ? self::notAuthorized($got) : $leadAds->subscribe($got['id'], $got['access_token']);
            $source->forceFill((is_array($got) ? ['secret' => $got['access_token'], 'status' => $problem === null ? 'active' : 'error'] : []) + [
                'last_error' => match (true) {
                    $problem === null => null,
                    is_string($got) => mb_substr($problem, 0, 500),
                    default => mb_substr(__('No se pudo suscribir la página a los clientes potenciales: :msg', ['msg' => $problem]), 0, 500),
                },
            ])->save();
        }
        if ($waiting && $this->attempts() < $this->tries) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
        }
    }

    /** @param array{id: string, name: string, access_token: string, instagram_id: string|null}|string $page su token, o por qué Meta no lo dio */
    private function account(ChannelAccount $account, MetaSocialDriver $driver, array|string $page): void
    {
        if (is_string($page)) {
            $account->forceFill(['last_error' => mb_substr(self::notAuthorized($page), 0, 500)])->save();

            return;
        }
        $account->mergeConfig(['page_access_token' => $page['access_token']]);
        try {
            $driver->verify(array_map(fn ($v) => (string) $v, array_filter((array) $account->config, 'is_scalar')));
        } catch (RuntimeException|ConnectionException $e) {
            // Volvió la página pero no su cuenta de Instagram, por ejemplo.
            $account->forceFill(['last_error' => $account->withAdvice($e->getMessage())])->save();

            return;
        }
        $subscribed = ConnectSocialAccount::subscribe($driver, (array) $account->config);
        $account->mergeConfig($subscribed['config']);
        $account->forceFill(['status' => $account->status === 'error' ? 'active' : $account->status, 'last_error' => $subscribed['problem']])->save();
        // Meta aceptó la página otra vez (0.77.0): lo que esperaba sale, aunque el token sea el mismo y solo faltara un permiso.
        app(ChannelHealth::class)->retry($account);
    }

    private static function notAuthorized(string $why): string
    {
        return __('Al volver a conectar Meta, esta página no quedó autorizada (:msg). Vuelve a conectar Meta en Conexiones y deja marcada la página.', ['msg' => rtrim(explode(' — ', $why)[0], '. ')]);
    }
}
