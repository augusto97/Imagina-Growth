<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsContactNames;
use App\Domain\Messaging\Jobs\FillImaginaWhatsContactNames;
use App\Domain\Messaging\Jobs\FillImaginaWhatsNames;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Console\Command;

/**
 * Trae el nombre de WhatsApp de quienes ya escribieron por los números de Imagina Whats (0.36.3, FillImaginaWhatsNames).
 * El programador lo corre cada hora con `--pending`, que solo toma los números que aún no lo hicieron: después de
 * actualizar o de conectar un número nuevo, nadie tiene que correrlo. Sin `--pending` lo repite para todos.
 *
 * En cada vuelta también busca el nombre con el que el negocio guardó a esas personas en sus contactos (0.36.4,
 * FillImaginaWhatsContactNames): solo las que aún no lo tienen y no se buscaron hace poco, en los números cuya clave
 * tiene el permiso `contacts.view`.
 */
final class FillImaginaWhatsNamesCommand extends Command
{
    protected $signature = 'igr:imagina-whats:names {--days=90} {--workspace=*} {--pending}';

    protected $description = 'Llena el nombre de los contactos con el de su perfil de WhatsApp (Imagina Whats)';

    public function handle(): int
    {
        $days = max(1, min(365, (int) $this->option('days')));
        $workspaces = array_values(array_filter((array) $this->option('workspace'), 'is_string'));
        $query = ChannelAccount::withoutWorkspaceScope()->where('provider', ChannelAccount::IMAGINA_WHATS)->where('status', '!=', 'disconnected');
        if ($workspaces !== []) {
            $query->whereIn('workspace_id', $workspaces);
        }
        $dispatched = 0;
        $books = 0;
        foreach ($query->get() as $account) {
            if (! ImaginaWhatsContactNames::denied($account)) {
                FillImaginaWhatsContactNames::dispatch($account->workspace_id, $account->id);
                $books++;
            }
            if ($this->option('pending') && is_string(($account->config ?? [])['names_filled_at'] ?? null)) {
                continue;
            }
            FillImaginaWhatsNames::dispatch($account->workspace_id, $account->id, $days);
            $dispatched++;
        }
        $this->line("Números revisados: {$dispatched}; contactos buscados en: {$books}");

        return self::SUCCESS;
    }
}
