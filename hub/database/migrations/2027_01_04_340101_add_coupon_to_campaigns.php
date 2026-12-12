<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cupón único por persona en las campañas (0.34.0, revisión de módulos M13). La campaña guarda las reglas del cupón
 * (`coupon`: {kind, amount, expires_in_days, minimum_amount, prefix}; null = sin cupón) y cada destinatario, el cupón que
 * se le emitió (`coupon_id`, de `coupons_issued`) y cuántas veces falló la tienda al crearlo (`coupon_attempts`). Así un
 * envío aplazado o repetido reutiliza el mismo cupón y nadie recibe dos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->json('coupon')->nullable()->after('holdout_pct');
        });
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->char('coupon_id', 26)->nullable()->after('message_id');
            $table->unsignedTinyInteger('coupon_attempts')->default(0)->after('coupon_id');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn(['coupon_id', 'coupon_attempts']);
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('coupon');
        });
    }
};
