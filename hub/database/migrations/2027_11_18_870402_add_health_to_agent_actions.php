<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo va cada acción propia del agente (0.87.0, docs/diseno/acciones-revisor.md §3.5, `ActionHealth`): cuántas fallas
 * seguidas lleva el sistema del negocio, la última y, si la pausamos por eso, desde cuándo y hasta qué hora no se ofrece.
 * `status` sigue siendo lo que decidió una persona (borrador, activa o pausada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->unsignedSmallInteger('fail_streak')->default(0)->after('last_used_at');
            $table->string('fail_error', 16)->nullable()->after('fail_streak');              // ActionHealth::FAULTS
            $table->unsignedSmallInteger('fail_status')->nullable()->after('fail_error');    // el código HTTP, si contestó
            $table->timestamp('failed_at')->nullable()->after('fail_status');
            $table->timestamp('down_since')->nullable()->after('failed_at');                 // null: no está pausada por fallar
            $table->timestamp('down_until')->nullable()->after('down_since');                // hasta esa hora no se ofrece
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->dropColumn(['fail_streak', 'fail_error', 'fail_status', 'failed_at', 'down_since', 'down_until']);
        });
    }
};
