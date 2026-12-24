<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Login;

use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Con qué se entra a una app en este momento (0.90.0). El permiso de una entrada con cuenta vence cada rato: aquí se renueva, una sola vez aunque dos
 * chats lo pidan juntos (hay apps que anulan todo si se gasta dos veces la misma renovación).
 */
final class AppTokens
{
    /** Se renueva un poco antes de que venza. */
    private const EARLY_SECONDS = 60;

    /**
     * @param  string|null  $refused  el permiso que la app acaba de rechazar, aunque no haya vencido
     *
     * @throws AppError `auth` si hay que volver a entrar
     */
    public static function access(AgentApp $app, Deadline $deadline, ?string $refused = null): AppAccess
    {
        if ($app->auth !== 'login' || self::works($app, $refused)) {
            return $app->access();
        }
        try {
            return Cache::lock('igr-apps:token:'.$app->id, 30)->block(max(1, (int) floor(min(10, $deadline->left()))), function () use ($app, $deadline, $refused): AppAccess {
                $fresh = AgentApp::query()->where('workspace_id', $app->workspace_id)->find($app->id) ?? throw new AppError('gone');
                $app->setRawAttributes($fresh->getAttributes(), true);

                return self::works($app, $refused) ? $app->access() : self::renew($app, $deadline);
            });
        } catch (LockTimeoutException) {
            throw new AppError('timeout');
        }
    }

    private static function works(AgentApp $app, ?string $refused): bool
    {
        $token = $app->secret('access_token');

        return $token !== null && $token !== $refused && ($app->expires_at === null || $app->expires_at->greaterThan(now()->addSeconds(self::EARLY_SECONDS)));
    }

    private static function renew(AgentApp $app, Deadline $deadline): AppAccess
    {
        $refresh = $app->secret('refresh_token') ?? throw new AppError('auth');
        $tokens = LoginClient::renew($app->secrets, $refresh, $deadline);
        DB::transaction(function () use ($app, $tokens, $refresh): void {
            $now = AgentApp::query()->where('workspace_id', $app->workspace_id)->lockForUpdate()->find($app->id) ?? throw new AppError('gone');
            $app->setRawAttributes($now->getAttributes(), true);
            // Si mientras tanto alguien volvió a entrar, quizás con otra cuenta, manda lo nuevo.
            if ($app->secret('refresh_token') === $refresh) {
                // Sin renovación nueva, sirve la de antes.
                $app->forceFill(['secrets' => array_replace($app->secrets, array_filter(['access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token']], fn (?string $t): bool => $t !== null)),
                    'expires_at' => $tokens['expires_in'] !== null ? now()->addSeconds($tokens['expires_in']) : null])->save();
            }
        });

        return $app->access();
    }
}
