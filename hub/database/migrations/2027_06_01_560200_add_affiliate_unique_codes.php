<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Código de un solo uso por clic para afiliados (0.56.0, modulos.md M14, api-connector.md §8.3).
 *
 * `affiliates.unique_codes`: `{enabled, kind: percent|fixed_cart|free_shipping, amount, expires_in_days}`; null o
 * `enabled: false` = apagado (por defecto). Lo lee `Referrals\Support\UniqueCodes`.
 *
 * `coupons_issued.visitor_hash`: HMAC-SHA256 del `anonymous_id` del navegador al que se le dio el cupón (nunca el valor
 * en claro), para devolverle el mismo código mientras siga activo y sin usar. Lo usan los cupones `source_type:
 * affiliate`; los demás lo dejan en null. La búsqueda ya va acotada por el índice (workspace_id, source_type, source_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliates', function (Blueprint $table) {
            $table->json('unique_codes')->nullable()->after('commission');
        });

        Schema::table('coupons_issued', function (Blueprint $table) {
            $table->char('visitor_hash', 64)->nullable()->after('contact_id');
        });
    }

    public function down(): void
    {
        Schema::table('coupons_issued', function (Blueprint $table) {
            $table->dropColumn('visitor_hash');
        });
        Schema::table('affiliates', function (Blueprint $table) {
            $table->dropColumn('unique_codes');
        });
    }
};
