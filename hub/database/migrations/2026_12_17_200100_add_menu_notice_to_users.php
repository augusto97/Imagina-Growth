<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.20.0 (docs/diseno/enfoque-v3.md §3, «Aviso del menú nuevo»): cuándo la persona cerró el aviso de que el menú
 * cambió en la 0.15.0. Va en la persona, no en el espacio de trabajo: el aviso sale una sola vez aunque tenga varios
 * negocios. Quién lo ve: `App\Domain\Workspaces\Support\MenuNotice`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('menu_notice_seen_at')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('menu_notice_seen_at');
        });
    }
};
