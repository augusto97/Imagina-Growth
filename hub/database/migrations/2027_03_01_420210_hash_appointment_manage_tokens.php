<?php

declare(strict_types=1);

use App\Domain\Bookings\Support\ManageToken;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * El token del enlace de una cita deja de estar en claro (CLAUDE.md §3.9): `manage_token` pasa a cifrado (por eso
 * `text`) y se busca por `manage_token_hash`. Los enlaces que ya salieron siguen sirviendo: su huella es la misma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->text('manage_token')->nullable()->change();
            $table->char('manage_token_hash', 64)->nullable()->after('manage_token');
            $table->index(['workspace_id', 'manage_token_hash']);
        });

        ManageToken::sealPlain();
    }

    public function down(): void
    {
        DB::table('appointments')->whereNotNull('manage_token')->orderBy('id')->select(['id', 'manage_token'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('appointments')->where('id', $row->id)->update(['manage_token' => ManageToken::reveal((string) $row->manage_token)]);
                }
            });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'manage_token_hash']);
            $table->dropColumn('manage_token_hash');
            $table->string('manage_token', 64)->nullable()->change();
        });
    }
};
