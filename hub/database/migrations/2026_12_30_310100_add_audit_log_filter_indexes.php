<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de actividad legible (0.31.0, A8): la página va por cursor de ID (lo más nuevo primero) y se filtra por
 * persona; estos índices evitan ordenar todo el registro del espacio de trabajo en cada página.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['workspace_id', 'id'], 'audit_logs_workspace_id_id_index');
            $table->index(['workspace_id', 'user_id', 'id'], 'audit_logs_workspace_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_workspace_id_id_index');
            $table->dropIndex('audit_logs_workspace_user_id_index');
        });
    }
};
