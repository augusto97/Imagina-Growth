<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Quien pidió borrar sus datos quedaba con un bloqueo «manual», que frena todo: si volvía a escribir o a comprar, nadie
 * podía responderle ni le llegaban los avisos de su pedido (0.78.0, cumplimiento.md §9). Su motivo pasa a ser `erased`, que
 * solo frena el marketing.
 *
 * Los bloqueos no guardan de dónde salieron: se cambia solo el que coincide con un borrado de la auditoría (se anota unos
 * segundos después) y no con uno puesto a mano. Con la duda, se queda como estaba.
 */
return new class extends Migration
{
    /** El borrado anota los bloqueos y, al terminar (con ClickHouse y los sitios), la auditoría. */
    private const DELETE_TAKES_MINUTES = 10;

    public function up(): void
    {
        DB::table('suppressions')->where('reason', 'manual')->select(['id', 'workspace_id', 'channel', 'created_at'])->chunkById(500, function ($rows): void {
            $erased = [];
            foreach ($rows as $row) {
                $at = Carbon::parse((string) $row->created_at);
                $audit = fn (string $action, Carbon $from, Carbon $to) => DB::table('audit_logs')->where('workspace_id', $row->workspace_id)
                    ->where('action', $action)->whereBetween('created_at', [$from, $to]);
                if ($audit('contact.deleted', $at->copy()->subSecond(), $at->copy()->addMinutes(self::DELETE_TAKES_MINUTES))->exists()
                    && ! $audit('suppression.added', $at->copy()->subSeconds(5), $at->copy()->addSeconds(5))->where('changes', 'like', '%"'.$row->channel.'"%')->exists()) {
                    $erased[] = $row->id;
                }
            }
            if ($erased !== []) {
                DB::table('suppressions')->whereIn('id', $erased)->update(['reason' => 'erased']);
            }
        });
    }

    public function down(): void
    {
        DB::table('suppressions')->where('reason', 'erased')->update(['reason' => 'manual']);
    }
};
