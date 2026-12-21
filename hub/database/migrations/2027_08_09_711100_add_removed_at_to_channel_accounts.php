<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un canal que **quitó una persona** (0.71.1, modulos.md M07): `channel_accounts.removed_at`. Antes, quitar un número o
 * una página en Conexiones lo dejaba `disconnected` igual que un token vencido o un número que Meta soltó, y la bandeja
 * avisaba para siempre «Tienes N canales desconectados». Ahora el aviso solo cuenta los que se cayeron solos.
 *
 * Lo que ya estaba desconectado se marca si lo quitó una persona:
 * - lo último que pasó con el canal en el registro de actividad fue `channel.disconnected` (quitarlo en Conexiones) de
 *   alguien del equipo, sin volver a conectarlo después (`channel.created`) ni que Meta lo soltara
 *   (`channel.disconnected_by_provider`);
 * - o alguien desconectó la cuenta de Meta en Conexiones (`connection.disconnected`) al mismo tiempo (dos minutos) que el
 *   canal quedó desconectado.
 */
return new class extends Migration
{
    private const ACTIONS = ['channel.disconnected', 'channel.disconnected_by_provider', 'channel.created'];

    public function up(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable()->after('last_error');
        });
        $this->backfill();
    }

    /** Marca lo que ya estaba desconectado (pública para la prueba). */
    public function backfill(): void
    {
        foreach (DB::table('channel_accounts')->where('status', 'disconnected')->whereNull('removed_at')->get(['id', 'workspace_id', 'updated_at']) as $account) {
            $last = DB::table('audit_logs')->where('subject_type', 'ChannelAccount')->where('subject_id', $account->id)
                ->whereIn('action', self::ACTIONS)->orderByDesc('created_at')->orderByDesc('id')->first(['action', 'user_id', 'created_at']);
            $removedAt = $last !== null && $last->action === 'channel.disconnected' && $last->user_id !== null ? $last->created_at : null;
            if ($removedAt === null && $account->updated_at !== null) {
                $at = strtotime((string) $account->updated_at);
                $removedAt = DB::table('audit_logs')->where('workspace_id', $account->workspace_id)->where('action', 'connection.disconnected')
                    ->whereNotNull('user_id')->whereBetween('created_at', [date('Y-m-d H:i:s', $at - 120), date('Y-m-d H:i:s', $at + 120)])
                    ->value('created_at');
            }
            if ($removedAt !== null) {
                DB::table('channel_accounts')->where('id', $account->id)->update(['removed_at' => $removedAt]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->dropColumn('removed_at');
        });
    }
};
