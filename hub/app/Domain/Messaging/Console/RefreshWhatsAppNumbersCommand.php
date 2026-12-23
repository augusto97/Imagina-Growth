<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Actions\ReconnectWhatsAppFromMeta;
use App\Domain\Messaging\Actions\RestrictWhatsAppAccount;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WhatsAppNumberHealth;
use App\Support\Console\KeepGoing;
use Illuminate\Console\Command;

/**
 * Cada hora (0.69.9): la calidad y el límite de mensajes de cada número oficial de WhatsApp activo, preguntados a Meta,
 * porque su aviso ya no trae el color de la calidad (`WhatsAppNumberHealth`). También mira los que esperan a que Meta los
 * reconecte por un cambio de celular (0.75.0, `ReconnectWhatsAppFromMeta::check`), quita las restricciones de Meta que ya
 * vencieron y ve si un número con problemas ya puede enviar (0.77.0).
 */
final class RefreshWhatsAppNumbersCommand extends Command
{
    protected $signature = 'igr:whatsapp:numbers';

    protected $description = 'Actualiza la calidad y el límite de mensajes de los números oficiales de WhatsApp';

    public function handle(MetaCloudDriver $meta, ReconnectWhatsAppFromMeta $reconnect, RestrictWhatsAppAccount $restrictions): int
    {
        $ok = $failed = 0;
        // La marca va en `config` (cifrada): también la puede tener uno en pausa.
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->whereIn('status', [ChannelAccount::RECONNECTING, 'paused', 'error'])->orderBy('id')->get()
            ->each(fn (ChannelAccount $account): bool => self::keepGoing($account, fn () => $reconnect->check($account)));
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->whereNotNull('restriction')->orderBy('id')->get()
            ->each(fn (ChannelAccount $account): bool => self::keepGoing($account, fn () => $restrictions->expire($account) || $restrictions->recheck($account, $meta)));
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('status', 'active')->orderBy('id')
            ->each(fn (ChannelAccount $account): bool => self::keepGoing($account, function () use ($account, $meta, &$ok, &$failed): void {
                WhatsAppNumberHealth::refresh($account, $meta) ? $ok++ : $failed++;
            }));
        $this->line("Números al día: {$ok}; sin respuesta de Meta: {$failed}");

        return self::SUCCESS;
    }

    /** Un número que falla no deja sin revisar los demás (0.84.0). Devuelve siempre «sigue». */
    private static function keepGoing(ChannelAccount $account, callable $do): bool
    {
        KeepGoing::run('whatsapp.numbers', $do, ['workspace' => $account->workspace_id, 'channel' => $account->id]);

        return true;
    }
}
