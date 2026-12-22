<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audiencias (0.80.0): en qué cuenta de anuncios vive la lista (al cambiar de cuenta se crea en la nueva) y qué parte
 * de las personas reconoció la plataforma, con la última vez que se le preguntó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audience_syncs', function (Blueprint $table) {
            $table->string('platform_account', 64)->nullable()->after('platform_audience_id');
            $table->unsignedTinyInteger('match_rate')->nullable()->after('matched_count');
            $table->timestamp('match_checked_at')->nullable()->after('match_rate');
        });
    }

    public function down(): void
    {
        Schema::table('audience_syncs', fn (Blueprint $table) => $table->dropColumn(['platform_account', 'match_rate', 'match_checked_at']));
    }
};
