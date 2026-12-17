<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Connections\Assets\LinkedInAssets;
use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Support\Facades\DB;

/**
 * **La** cuenta de la página de LinkedIn en «Comentarios» (0.66.0): una `ChannelAccount` (`channel` linkedin, `provider`
 * `linkedin_page`, `external_id` = el ID de la organización, `oauth_connection_id` = la conexión de LinkedIn) por la
 * página elegida en la conexión, con los permisos de comentarios. Guarda los ajustes de la IA (`config.comment_ai`) y el
 * punto donde va la consulta de avisos (`config.comments.linkedin_cursor`, milisegundos).
 *
 * `sync` la crea o la vuelve a activar cuando hay página y permisos, y desconecta las demás de esa conexión (otra página
 * elegida, la conexión desconectada o sin los permisos). `DisconnectConnection` conserva sus ajustes de la IA, así una
 * reconexión la recupera tal como estaba. La llaman elegir la página (`LinkedInAssets::choose`), conectar
 * otra vez (`CompleteAuthorization`), desconectar (`DisconnectConnection`) y cada vuelta de la consulta.
 */
final class LinkedInPageAccount
{
    /** Los permisos que pide traer y contestar comentarios. */
    public static function granted(OAuthConnection $connection): bool
    {
        $scopes = (array) config('igr-connections.linkedin.scopes.comments', []);

        return $scopes !== [] && collect($scopes)->every(fn ($s) => is_string($s) && $connection->hasScope($s));
    }

    /** La cuenta activa de la página elegida, o null si no hay (o se acaba de desconectar). */
    public static function sync(OAuthConnection $connection): ?ChannelAccount
    {
        $page = LinkedInAssets::page($connection);
        $orgId = $connection->isActive() && $page !== null && self::granted($connection) ? LinkedInApi::idOf($page) : null;

        return DB::transaction(function () use ($connection, $page, $orgId): ?ChannelAccount {
            // Las de esta conexión y la de la misma página aunque venga de una conexión anterior (al volver a conectar se
            // recupera con sus comentarios y sus ajustes).
            $accounts = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $connection->workspace_id)
                ->where('provider', LinkedInPageDriver::PROVIDER)
                ->where(fn ($q) => $q->where('oauth_connection_id', $connection->id)->when($orgId !== null, fn ($q) => $q->orWhere('external_id', $orgId)))
                ->lockForUpdate()->get();
            foreach ($accounts as $account) {
                if ($account->oauth_connection_id === $connection->id && $account->external_id !== $orgId && $account->status !== 'disconnected') {
                    $account->forceFill(['status' => 'disconnected'])->save();
                }
            }
            if ($orgId === null || $page === null) {
                return null;
            }
            $name = self::pageName($connection, $page) ?? 'LinkedIn';
            $account = $accounts->first(fn (ChannelAccount $a) => $a->external_id === $orgId);
            if ($account === null) {
                $account = new ChannelAccount;
                $account->forceFill([
                    'workspace_id' => $connection->workspace_id,
                    'channel' => Channel::LinkedIn,
                    'provider' => LinkedInPageDriver::PROVIDER,
                    'external_id' => $orgId,
                    'is_default' => false,
                    'config' => [],
                ]);
            }
            $config = (array) ($account->config ?? []);
            if (! is_string($config['comments']['subscribed_at'] ?? null) || $account->status === 'disconnected') {
                // Desde aquí se traen los comentarios: la primera consulta mira `PollLinkedInComments::FIRST_DAYS` atrás.
                $config['comments'] = ['subscribed_at' => now()->toIso8601String()];
            }
            $account->forceFill([
                'oauth_connection_id' => $connection->id,
                'display_name' => mb_substr($name, 0, 120),
                'identity' => $page,
                'status' => 'active',
                'last_error' => null,
                'config' => $config,
            ])->save();

            return $account;
        });
    }

    /** La cuenta activa de la página de esta conexión, sin cambiar nada. */
    public static function of(OAuthConnection $connection): ?ChannelAccount
    {
        return ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $connection->workspace_id)
            ->where('provider', LinkedInPageDriver::PROVIDER)->where('oauth_connection_id', $connection->id)
            ->where('status', 'active')->first();
    }

    private static function pageName(OAuthConnection $connection, string $page): ?string
    {
        $found = collect((array) ($connection->asset('linkedin')['pages'] ?? []))->first(fn ($p) => is_array($p) && ($p['urn'] ?? null) === $page);
        $name = is_array($found) ? ($found['name'] ?? null) : null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }
}
