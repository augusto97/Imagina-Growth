<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Actions;

use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * Desconectar Imagina Base (0.64.0): quita el aviso en Base, borra la llave, lo que se sincronizaba y los enlaces de
 * registros. Los registros que ya están en las listas de Base se quedan allá.
 */
final class DisconnectBase
{
    public function __construct(private readonly EnsureBaseWebhook $webhook, private readonly RecordAuditLog $audit) {}

    public function handle(BaseConnection $connection, ?string $userId, bool $audit = true): void
    {
        $this->webhook->remove($connection);
        $syncIds = BaseSync::query()->where('connection_id', $connection->id)->pluck('id')->all();
        foreach (array_chunk($syncIds, 50) as $chunk) {
            BaseRecord::query()->whereIn('sync_id', $chunk)->delete();
        }
        BaseSync::query()->where('connection_id', $connection->id)->delete();
        if ($audit) {
            $this->audit->handle('imagina_base.disconnected', $connection, ['tenant' => $connection->tenant_name], $connection->workspace_id, userId: $userId);
        }
        $connection->delete();
    }
}
