<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imagina Base de ida y vuelta (0.64.0, modulos.md M19 y modelo-de-datos.md §9).
 *
 * - `base_connections`: la cuenta de Base del negocio, una por negocio. `config` va cifrado (el token `ib_pat_…` y el
 *   secreto del webhook que Base devuelve una sola vez) y nunca sale en la API.
 * - `base_syncs`: qué se sincroniza con qué lista (contactos, leads o pedidos; una lista por fuente), los campos
 *   emparejados con su dirección, los filtros y por dónde va (`cursor_at` + `cursor_id` sobre `updated_at`).
 * - `base_records`: qué registro de Base es cada contacto, lead o pedido, y una huella por campo de lo último que se
 *   escribió (para mandar solo lo que cambió y no devolver el eco de un cambio que llegó de Base).
 *
 * Los índices `(workspace_id, updated_at)` de contactos y leads, y `(workspace_id, projected_at)` de pedidos, dejan leer
 * lo que cambió desde la última vuelta sin recorrer la tabla entera.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('base_connections', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26)->unique();
            $table->string('base_url', 255);
            $table->text('config');
            $table->string('token_hint', 8)->nullable();
            $table->string('token_scope', 16)->nullable();
            $table->string('tenant_id', 40)->nullable();
            $table->string('tenant_name', 190)->nullable();
            $table->string('connected_as', 190)->nullable();
            $table->string('webhook_id', 40)->nullable();
            $table->string('webhook_status', 16)->nullable();
            $table->string('status', 16)->default('active');
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
        });

        Schema::create('base_syncs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('connection_id', 26);
            $table->string('source', 16);
            $table->unsignedBigInteger('list_id');
            $table->string('list_name', 190)->nullable();
            $table->string('list_slug', 120)->nullable();
            $table->longText('fields');
            $table->longText('options')->nullable();
            $table->longText('field_meta')->nullable();
            $table->longText('stats')->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('create_from_base')->default(false);
            $table->string('status', 16)->default('pending');
            $table->timestamp('cursor_at', 3)->nullable();
            $table->char('cursor_id', 26)->nullable();
            $table->timestamp('segment_cursor_at')->nullable();
            $table->timestamp('caught_up_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'source']);
            $table->index(['enabled', 'workspace_id']);
        });

        Schema::create('base_records', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('sync_id', 26);
            $table->char('source_id', 26);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->text('field_hashes')->nullable();
            $table->string('origin', 8)->default('growth');
            $table->timestamp('synced_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->unique(['sync_id', 'source_id']);
            $table->index(['sync_id', 'record_id']);
            $table->index(['workspace_id', 'source_id']);
            $table->index(['sync_id', 'failed_at']);
        });

        Schema::table('contacts', fn (Blueprint $table) => $table->index(['workspace_id', 'updated_at'], 'contacts_ws_updated'));
        Schema::table('leads', fn (Blueprint $table) => $table->index(['workspace_id', 'updated_at'], 'leads_ws_updated'));
        Schema::table('orders', fn (Blueprint $table) => $table->index(['workspace_id', 'projected_at'], 'orders_ws_projected'));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex('orders_ws_projected'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropIndex('leads_ws_updated'));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropIndex('contacts_ws_updated'));
        Schema::dropIfExists('base_records');
        Schema::dropIfExists('base_syncs');
        Schema::dropIfExists('base_connections');
    }
};
