<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Para buscar cada 5 minutos, en todos los negocios, los comentarios que la IA tomó y no terminó (0.81.0, `ReleaseStuckComments`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->index(['ai_status', 'ai_at'], 'social_comments_ai_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('social_comments', function (Blueprint $table) {
            $table->dropIndex('social_comments_ai_at_idx');
        });
    }
};
