<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las respuestas de los formularios del sitio (0.75.0, eventos.md v17): `site_forms`, cada formulario con sus preguntas y las
 * que el negocio decidió no guardar, y `form_submissions`, lo que respondió cada persona, cifrado (`data`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_forms', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->ulid('site_id');
            $table->string('form_plugin', 40);
            $table->string('form_id', 64);
            $table->string('name', 200)->nullable();
            $table->json('questions')->nullable();
            $table->json('skip')->nullable();
            $table->timestamp('last_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'site_id', 'form_plugin', 'form_id'], 'site_forms_unique');
        });
        Schema::create('form_submissions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->ulid('site_id')->nullable();
            $table->char('contact_id', 26);
            $table->char('lead_id', 26)->nullable();
            $table->char('event_id', 36);
            $table->string('form_plugin', 40);
            $table->string('form_id', 64);
            $table->string('form_name', 200)->nullable();
            $table->string('page_path', 500)->nullable();
            $table->longText('data');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['workspace_id', 'event_id']);
            $table->index(['workspace_id', 'contact_id', 'created_at']);
            $table->index(['workspace_id', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_submissions');
        Schema::dropIfExists('site_forms');
    }
};
