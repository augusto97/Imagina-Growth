<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los leads que llevan días en una etapa (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1), sin recorrer los que ya se cerraron. Uno de antes de
 * guardar cuándo cambió de etapa lleva ahí desde que se creó.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('leads')->whereNull('stage_changed_at')->update(['stage_changed_at' => DB::raw('created_at')]);
        Schema::table('leads', fn (Blueprint $table) => $table->index(['workspace_id', 'stage', 'stage_changed_at'], 'leads_stage_since'));
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropIndex('leads_stage_since'));
    }
};
