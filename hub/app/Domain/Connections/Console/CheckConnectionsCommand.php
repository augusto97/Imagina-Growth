<?php

declare(strict_types=1);

namespace App\Domain\Connections\Console;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Revisa cada noche las conexiones activas: Google renueva el token (así un acceso revocado se ve en el panel antes
 * de que falle una conversión), LinkedIn lo renueva cuando le quedan 7 días (y si no, pasa por `introspectToken`),
 * Meta pasa por `debug_token` y TikTok lista sus anunciantes. Un acceso que ya no
 * sirve queda `expired` con el aviso; una falla pasajera solo deja `last_error`. Al final manda los avisos por correo
 * de lo que vence en 7 días o en 1 y de lo que ya venció (ConnectionAlerts, una vez por cambio de estado).
 */
final class CheckConnectionsCommand extends Command
{
    protected $signature = 'igr:connections:check {--workspace= : ID público de un espacio de trabajo}';

    protected $description = 'Comprueba que las conexiones con Meta, Google, TikTok y LinkedIn sigan sirviendo';

    public function handle(ProviderRegistry $providers, ConnectionTokens $tokens, CurrentWorkspace $current, ConnectionAlerts $alertsService): int
    {
        $query = OAuthConnection::withoutWorkspaceScope()->where('status', OAuthConnection::ACTIVE)->orderBy('id');
        if (is_string($this->option('workspace'))) {
            $query->where('workspace_id', (string) preg_replace('/^ws_/', '', $this->option('workspace')));
        }
        $ok = $expired = $failed = 0;
        foreach ($query->lazyById(100) as $connection) {
            $workspace = Workspace::query()->find($connection->workspace_id);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($connection, $providers, $tokens, &$ok, &$expired, &$failed): void {
                try {
                    $tokens->needsRenewal($connection) ? $tokens->renew($connection) : $providers->for($connection->provider)->check($connection);
                    $connection->forceFill(['last_error' => null])->save();
                    $ok++;
                } catch (ConnectionError $e) {
                    if ($e->permanent) {
                        $tokens->markExpired($connection, $e->getMessage());
                        $expired++;
                    } else {
                        $connection->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
                        $failed++;
                    }
                } finally {
                    $connection->forceFill(['checked_at' => now()])->save();
                }
            });
        }
        // Avisos por correo de lo que vence en 7 días o en 1, o ya venció (una vez por cambio de estado).
        $alerts = $alertsService->sweep(is_string($this->option('workspace')) ? (string) preg_replace('/^ws_/', '', $this->option('workspace')) : null);
        $this->info("Conexiones al día: {$ok}; vencidas: {$expired}; con fallas pasajeras: {$failed}; avisos enviados: {$alerts}.");

        return self::SUCCESS;
    }
}
