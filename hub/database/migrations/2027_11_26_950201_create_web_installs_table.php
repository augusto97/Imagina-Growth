<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo está puesta la línea de código en cada web que no es de WordPress (0.95.0, modelo-de-datos.md §1, docs/diseno/en-cualquier-web.md §2.3).
 *
 * `sites.script_seen_at` dice cuándo se vio funcionar en una visita; esto, si está escrita en la página:
 * - `via`: pegada en la web (`code`) o puesta con Google Tag Manager (`tag_manager`): ahí no se ve en la página y nunca se avisa que desapareció.
 * - `html_seen_at` y `html_page`: la última vez que se leyó en la página y en cuál; vacías si nunca se ha visto escrita.
 * - `checked_at` y `last_check`: la última vez que se miró y lo que pasó, en claves (`CheckWebLine`); nada de lo que dice la página.
 * - `missing_since` y `misses`: desde cuándo ya no está y en cuántas revisiones seguidas; `fails`: las que no pudieron leer la web.
 * - `next_check_at`: cuándo la mira `igr:sites:web-line`; vacía, no se mira sola.
 * - `link_nonce` y `link_expires_at`: el enlace con los pasos para quien maneja la web (`InstallLink`); sin `link_nonce`, está anulado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_installs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26)->unique();
            $table->string('via', 16)->default('code');
            $table->timestamp('html_seen_at')->nullable();
            $table->string('html_page', 255)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->json('last_check')->nullable();
            $table->timestamp('missing_since')->nullable();
            $table->unsignedTinyInteger('misses')->default(0);
            $table->unsignedTinyInteger('fails')->default(0);
            $table->timestamp('next_check_at')->nullable();
            $table->char('link_nonce', 32)->nullable();
            $table->timestamp('link_expires_at')->nullable();
            $table->char('link_created_by', 26)->nullable();
            $table->timestamps();
            $table->index('next_check_at', 'web_installs_due');
            $table->index('workspace_id', 'web_installs_workspace');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->foreign('site_id')->references('id')->on('sites')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_installs');
    }
};
