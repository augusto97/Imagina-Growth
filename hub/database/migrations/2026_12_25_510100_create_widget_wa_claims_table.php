<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.30.0 «Recíbelo por WhatsApp» (revisión de módulos W3, modulos.md M12).
 *
 * - `widget_wa_claims`: cada toque a «Recíbelo por WhatsApp» de un popup, un teaser o una ruleta. El navegador registra
 *   el código (`W` + 7, el mismo que va en «(ref: …)» del mensaje prellenado) con el navegador, la variante, la página y
 *   el código de referido; cuando la persona escribe, el hub le entrega el cupón en el chat (`status`: pending →
 *   delivered, already —ya lo tenía—, failed —no se pudo generar— o expired —el widget ya no está—), con el contacto, el
 *   mensaje, el cupón y si se le preguntó y aceptó recibir novedades.
 * - `widget_captures.via`: por dónde dejó sus datos (`form` o `whatsapp`); null en las capturas de antes (formulario).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('widget_wa_claims', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('widget_id', 26);
            $table->char('site_id', 26);
            $table->string('variant', 8)->nullable();
            $table->char('code', 8);
            $table->string('anonymous_id', 64)->nullable();
            $table->string('page_url', 500)->nullable();
            $table->string('referral_code', 32)->nullable();
            $table->string('status', 16)->default('pending');
            $table->char('contact_id', 26)->nullable();
            $table->char('message_id', 26)->nullable();
            $table->char('coupon_id', 26)->nullable();
            $table->timestamp('consent_asked_at')->nullable();
            $table->timestamp('consent_granted_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['workspace_id', 'code']);
            $table->index(['workspace_id', 'widget_id', 'created_at']);
            $table->index(['workspace_id', 'contact_id']);
        });

        Schema::table('widget_captures', function (Blueprint $table) {
            $table->string('via', 16)->nullable()->after('was_known');
        });
    }

    public function down(): void
    {
        Schema::table('widget_captures', function (Blueprint $table) {
            $table->dropColumn('via');
        });
        Schema::dropIfExists('widget_wa_claims');
    }
};
