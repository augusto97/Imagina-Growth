<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El tema que el negocio no trata en público y que tocaba un comentario (0.86.0, docs/diseno/comentarios-ia.md): así la lista
 * dice por qué se lo pasó al equipo. Es el nombre que escribió el negocio, cifrado como el comentario.
 *
 * `ai_reason` suma `topic` (tocaba un tema de esos), `chosen` (el negocio le dejó esa clase de comentario a su equipo), `words`
 * (usaba una palabra que no quiere) y `long` (quedó muy largo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->text('ai_topic')->nullable()->after('ai_intent');
        });
    }

    public function down(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->dropColumn('ai_topic');
        });
    }
};
