<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comentarios de la página de LinkedIn (0.66.0, modulos.md M11): LinkedIn nombra cada comentario con una URN
 * (`urn:li:comment:(urn:li:activity:…,…)`) y a quien comenta con otra (`urn:li:person:…`), más largas que los IDs de Meta.
 * Se ensanchan las columnas de IDs de `social_comments`; los datos no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->string('external_id', 160)->change();
            $table->string('post_id', 160)->nullable()->change();
            $table->string('parent_external_id', 160)->nullable()->change();
            $table->string('author_id', 80)->change();
            $table->string('reply_external_id', 160)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->string('external_id', 80)->change();
            $table->string('post_id', 80)->nullable()->change();
            $table->string('parent_external_id', 80)->nullable()->change();
            $table->string('author_id', 40)->change();
            $table->string('reply_external_id', 80)->nullable()->change();
        });
    }
};
