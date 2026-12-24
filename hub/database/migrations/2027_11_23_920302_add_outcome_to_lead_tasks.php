<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «¿Cómo te fue?» (0.92.0, docs/diseno/venta-en-el-chat.md §5): lo que pasó en una llamada o una tarea que ya se hizo: `answered`
 * (contestó), `no_answer` (no contestó), `will_tell` (quedó de avisar) u `other`. Null: nadie lo dijo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->string('outcome', 16)->nullable()->after('done_by');
        });
    }

    public function down(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table) {
            $table->dropColumn('outcome');
        });
    }
};
