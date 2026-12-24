<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;
use Illuminate\Support\Facades\DB;

/**
 * La cuenta de Google se desconectó o volvió (0.90.0). Lo llaman `DisconnectConnection` y `CompleteAuthorization` con la conexión
 * `subject = sheets`.
 *
 * - **Al desconectar** deja de escribirse y se olvida lo pendiente.
 * - **Al conectar la misma cuenta**, lo que se detuvo por eso sigue solo donde iba, con lo que pasó mientras tanto. Lo que pausó una
 *   persona sigue en pausa.
 * - **Al conectar otra**, las hojas de la anterior no se pueden abrir: cada una lo dice y ofrece crear una en esta.
 */
final class ExportAccounts
{
    /** Los problemas que se pueden arreglar conectando la cuenta. */
    private const BY_ACCOUNT = ['auth', 'gone', 'forbidden'];

    public static function left(string $workspaceId): void
    {
        foreach (SheetLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('use', 'export')->whereIn('status', ['on', 'broken'])->get() as $link) {
            $link->forceFill(['status' => 'off', 'options' => ['paused_by' => 'disconnect'] + (array) $link->options, 'problem' => null, 'problem_detail' => null, 'problem_at' => null, 'next_at' => null])->save();
            ExportQueue::drop($link);
        }
        ExportIndex::forget($workspaceId);
    }

    public static function arrived(string $workspaceId): void
    {
        $account = self::name($workspaceId);
        foreach (SheetLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where(fn ($q) => $q->where('use', 'export')->orWhere('problem', 'auth'))->get() as $link) {
            if ($link->use !== 'export') {
                $link->resume();   // la que usa una acción del agente

                continue;
            }
            [$stopped, $made] = [isset($link->options['paused_by']), $link->options['account'] ?? null];
            if ($link->status === 'off' && ! $stopped) {
                continue;
            }
            if ($account !== null && $made !== null && $made !== $account) {
                $link->broke('gone');   // sin llamar a Google ni mandar un aviso: quien la cambió está mirando la tarjeta

                continue;
            }
            if ($stopped) {
                self::follow($link);
            } elseif ($link->status === 'broken' && in_array($link->problem, self::BY_ACCOUNT, true)) {
                $link->resume();
            }
            if ($link->isOn()) {
                WriteSheet::dispatch($link->id, $workspaceId)->afterCommit();
            }
        }
        ExportIndex::forget($workspaceId);
    }

    /** Sigue guardando donde iba: entra lo que pasó mientras estaba detenida y se corrige lo que cambió. */
    public static function follow(SheetLink $link): void
    {
        DB::transaction(function () use ($link): void {
            $link->resume();
            $link->forceFill(['options' => array_diff_key((array) $link->options, ['paused_by' => true]), 'filled_at' => null])->save();
            ExportQueue::refresh($link);
        });
        ExportIndex::forget($link->workspace_id);
    }

    /** Con qué cuenta de Google se hace una hoja, para decirlo si después se conecta otra. */
    public static function name(string $workspaceId): ?string
    {
        return SheetsConnection::of($workspaceId)?->account_name;
    }
}
