<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las ventas de una tienda que se quitó pueden dejar de contar (0.84.0, S36 y S37): `sites.sales_excluded` dice cuáles
 * (`repeated`: solo las que también están en otra tienda; `all`: todas) y cada pedido recuerda cómo estaba, para volver a
 * contarlo. `sites.alerts` guarda qué se avisó de cada tienda y cuándo (S9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('sales_excluded', 10)->nullable();
            $table->timestamp('sales_excluded_at')->nullable();
            $table->json('alerts')->nullable();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('excluded_status', 40)->nullable();
            $table->boolean('excluded_paid')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['excluded_status', 'excluded_paid']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['sales_excluded', 'sales_excluded_at', 'alerts']);
        });
    }
};
