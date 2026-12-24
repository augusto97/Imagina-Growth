<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El cupón, solo para quien lo necesita (0.94.0, docs/diseno/reglas-y-ritmo.md §6, modelo-de-datos.md §5).
 *
 * - `campaigns.coupon_need`: la regla que se eligió ({share, min_orders, days}), el mensaje de quienes compran sin descuento (`template_id`)
 *   y, si ese mensaje todavía no puede salir, en qué va (`later`, `wait`); null = el cupón va para todas las personas, como siempre.
 * - `campaign_recipients.coupon_group`: `coupon` o `plain` (sin cupón), congelado al armar la lista con lo que dijo la revisión. También en
 *   el grupo de control, para comparar cada grupo con el suyo; null = la campaña no reparte el cupón.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->json('coupon_need')->nullable()->after('coupon');
        });
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->string('coupon_group', 8)->nullable()->after('variant');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn('coupon_group');
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('coupon_need');
        });
    }
};
