<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Borra los clientes de OAuth del MCP que nunca se usaron (0.67.0, auditoría de seguridad A14 y B23). El registro
 * dinámico (`POST /oauth/register`) es público, como pide el MCP: cualquiera crea un cliente. Uno que a los `DAYS` días
 * no tiene ningún código, token ni conexión en un negocio no sirve para nada y se borra. Corre cada noche
 * (routes/console.php).
 */
final class PruneMcpOAuthClientsCommand extends Command
{
    public const DAYS = 7;

    protected $signature = 'igr:mcp:prune-clients {--dry-run : Solo dice cuántos borraría}';

    protected $description = 'Borra los clientes de OAuth del MCP que se registraron y nunca se usaron';

    public function handle(): int
    {
        $query = DB::table('oauth_clients')
            ->where('created_at', '<', now()->subDays(self::DAYS))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('oauth_access_tokens')->whereColumn('oauth_access_tokens.client_id', 'oauth_clients.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('oauth_auth_codes')->whereColumn('oauth_auth_codes.client_id', 'oauth_clients.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('api_clients')->whereColumn('api_clients.oauth_client_id', 'oauth_clients.id'));
        if ($this->option('dry-run')) {
            $this->line((string) $query->count());

            return self::SUCCESS;
        }
        $deleted = 0;
        do {
            $ids = (clone $query)->limit(1000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : DB::table('oauth_clients')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);
        $this->line((string) $deleted);

        return self::SUCCESS;
    }
}
