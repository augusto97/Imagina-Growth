<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos del navegador a compradores (0.57.0, modulos.md M07, cumplimiento.md §10.8).
 *
 * `shopper_push_subscriptions`: una suscripción de push web por navegador y sitio. `endpoint` (la dirección del servicio
 * de push del navegador) y `keys` (`p256dh`, `auth`) van **cifrados**; `endpoint_hash` es su HMAC para encontrarla sin
 * descifrar (único por sitio). `anonymous_id` es el `aid` del tracker (no es un dato personal directo) y `contact_id` se
 * liga cuando ese navegador ya es de alguien. `browser` y `platform` son la familia del navegador y del sistema (el user
 * agent no se guarda). `consent` es la prueba del permiso: el texto mostrado, la página sin consulta y la fecha.
 * `source`: `cart`, `watch` o `prompt`; `status`: `active`, `expired` (el servicio respondió 404/410) o `unsubscribed`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopper_push_subscriptions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->string('anonymous_id', 64)->nullable();
            $table->text('endpoint');                            // cifrado
            $table->char('endpoint_hash', 64);                   // HMAC del endpoint
            $table->text('keys');                                // cifrado: {p256dh, auth}
            $table->string('browser', 12)->default('other');     // chrome | edge | firefox | samsung | opera | other
            $table->string('platform', 12)->default('other');    // android | windows | mac | linux | other
            $table->string('source', 10);                        // cart | watch | prompt
            $table->json('consent')->nullable();                 // {text, page_url, granted_at}
            $table->string('status', 14)->default('active');     // active | expired | unsubscribed
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('last_clicked_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'endpoint_hash'], 'shopper_push_site_endpoint_unique');
            $table->index(['workspace_id', 'contact_id'], 'shopper_push_ws_contact_idx');
            $table->index(['workspace_id', 'anonymous_id'], 'shopper_push_ws_anonymous_idx');
            $table->index(['workspace_id', 'status', 'created_at'], 'shopper_push_ws_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopper_push_subscriptions');
    }
};
