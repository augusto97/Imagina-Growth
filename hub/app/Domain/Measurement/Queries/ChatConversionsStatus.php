<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Queries;

use App\Analytics\Ch;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * Los avisos a Meta de los chats de anuncios de WhatsApp como un destino más de Medición (0.75.0): si están encendidos,
 * si falta el permiso, el último que recibió Meta y el error si el más reciente falló. Sale de la bitácora de entregas
 * (`conversion_deliveries`, 90 días): no hay una fila de destino que lo guarde.
 */
final class ChatConversionsStatus
{
    public function __construct(private readonly ChatConversions $chats) {}

    /**
     * `available`: hay un número oficial de WhatsApp conectado. `log`: si la bitácora respondió.
     *
     * @return array{available: bool, enabled: bool, missing_permission: bool, log: bool, last_delivered_at: string|null, last_event: string|null,
     *     delivered_30d: int, last_error: string|null, last_error_at: string|null}
     */
    public function handle(Workspace $workspace): array
    {
        $accounts = ChannelAccount::query()->where('workspace_id', $workspace->id)->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->get()
            ->filter(fn (ChannelAccount $a) => MetaMessagingTarget::eligible($a));
        $out = [
            'available' => $accounts->isNotEmpty(),
            'enabled' => $this->chats->enabled($workspace),
            'missing_permission' => $accounts->contains(fn (ChannelAccount $a) => MetaMessagingTarget::missingScope($a)),
            'log' => true, 'last_delivered_at' => null, 'last_event' => null, 'delivered_30d' => 0, 'last_error' => null, 'last_error_at' => null,
        ];
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                'SELECT status, formatDateTime(max(delivered_at), \'%FT%T.%fZ\', \'UTC\') AS at, argMax(conversion, delivered_at) AS event,
                        argMax(error, delivered_at) AS error, countIf(delivered_at >= now() - toIntervalDay(30)) AS recent
                 FROM conversion_deliveries
                 WHERE workspace_id = {workspace_id:UInt32} AND target = {target:String} AND final = 1 AND status IN (\'delivered\', \'failed\')
                 GROUP BY status',
                ['target' => MetaMessagingTarget::KEY],
            );
        } catch (Throwable) {
            return ['log' => false] + $out;
        }
        $by = array_column($rows, null, 'status');
        if (isset($by['delivered'])) {
            $out = ['last_delivered_at' => (string) $by['delivered']['at'], 'last_event' => (string) $by['delivered']['event'], 'delivered_30d' => (int) $by['delivered']['recent']] + $out;
        }
        // Un error que ya se arregló (después salió otro bien) no se muestra.
        if (isset($by['failed']) && (string) $by['failed']['at'] > (string) $out['last_delivered_at']) {
            $out = ['last_error' => (string) $by['failed']['error'], 'last_error_at' => (string) $by['failed']['at']] + $out;
        }

        return $out;
    }
}
