<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comisiones de pedidos anteriores a la 0.78.0 que ya habrían cumplido el plazo nuevo: esperan a que el negocio las
 * apruebe en vez de pagarse de golpe. Los referidos usan `review_status = held`, sin columna nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_conversions', function (Blueprint $table) {
            $table->timestamp('held_at')->nullable()->after('qualifies_at');
        });
    }

    public function down(): void
    {
        Schema::table('affiliate_conversions', function (Blueprint $table) {
            $table->dropColumn('held_at');
        });
    }
};
