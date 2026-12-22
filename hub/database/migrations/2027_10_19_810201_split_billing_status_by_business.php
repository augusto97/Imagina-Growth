<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.81.0 (modulos.md M21): el estado de cobro en dos niveles. La cuenta entera se frena por una factura vencida o una
 * prueba que terminó; pasarse del volumen frena solo a ese negocio (`workspaces.usage_status`). Además, el estado puesto a
 * mano queda con su motivo y su fecha, y se guarda si ya se avisó del fin de la prueba.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('trial_notice_at')->nullable()->after('trial_ends_at');
            $table->timestamp('billing_manual_at')->nullable()->after('grace_ends_at');
            $table->timestamp('billing_manual_until')->nullable()->after('billing_manual_at');
            $table->string('billing_manual_reason', 200)->nullable()->after('billing_manual_until');
            $table->char('billing_manual_by', 26)->nullable()->after('billing_manual_reason');
        });
        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('usage_status', 16)->nullable(); // null | grace | suspended
            $table->timestamp('usage_grace_ends_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn(['usage_status', 'usage_grace_ends_at']));
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn([
            'trial_notice_at', 'billing_manual_at', 'billing_manual_until', 'billing_manual_reason', 'billing_manual_by',
        ]));
    }
};
