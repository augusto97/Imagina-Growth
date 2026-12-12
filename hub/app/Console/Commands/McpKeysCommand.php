<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Passport\Passport;

/**
 * Las llaves con las que el hub firma los tokens OAuth del servidor MCP (0.34.0, A14). Las crea solo si faltan, en
 * `storage/` (compartido entre versiones), así que el actualizador la corre en cada versión sin cambiar nada; con una
 * sola de las dos, las crea de nuevo (los tokens anteriores dejan de servir y Claude pide entrar otra vez).
 */
final class McpKeysCommand extends Command
{
    protected $signature = 'igr:mcp:keys';

    protected $description = 'Crea las llaves de OAuth del servidor MCP si faltan';

    public function handle(): int
    {
        if (filled(config('passport.private_key')) && filled(config('passport.public_key'))) {
            $this->line(__('Las llaves de OAuth vienen de la configuración.'));

            return self::SUCCESS;
        }
        $private = is_file(Passport::keyPath('oauth-private.key'));
        $public = is_file(Passport::keyPath('oauth-public.key'));
        if ($private && $public) {
            $this->line(__('Las llaves de OAuth ya existen.'));

            return self::SUCCESS;
        }

        return $this->call('passport:keys', ['--force' => $private || $public]);
    }
}
