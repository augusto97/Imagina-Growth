<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * De qué cobro automático ya se avisó (0.87.0, modulos.md M21): el aviso sale una vez por cobro, unos días antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_subscriptions', function (Blueprint $table) {
            $table->timestamp('told_charge_at')->nullable()->after('next_charge_at');
        });
    }

    public function down(): void
    {
        Schema::table('billing_subscriptions', function (Blueprint $table) {
            $table->dropColumn('told_charge_at');
        });
    }
};
