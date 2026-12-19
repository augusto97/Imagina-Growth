<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WhatsAppNumberHealth;
use Illuminate\Console\Command;

/**
 * Cada hora (0.69.9): la calidad y el límite de mensajes de cada número oficial de WhatsApp activo, preguntados a Meta,
 * porque su aviso ya no trae el color de la calidad (`WhatsAppNumberHealth`).
 */
final class RefreshWhatsAppNumbersCommand extends Command
{
    protected $signature = 'igr:whatsapp:numbers';

    protected $description = 'Actualiza la calidad y el límite de mensajes de los números oficiales de WhatsApp';

    public function handle(MetaCloudDriver $meta): int
    {
        $ok = $failed = 0;
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('status', 'active')->orderBy('id')
            ->each(function (ChannelAccount $account) use ($meta, &$ok, &$failed): void {
                WhatsAppNumberHealth::refresh($account, $meta) ? $ok++ : $failed++;
            });
        $this->line("Números al día: {$ok}; sin respuesta de Meta: {$failed}");

        return self::SUCCESS;
    }
}
