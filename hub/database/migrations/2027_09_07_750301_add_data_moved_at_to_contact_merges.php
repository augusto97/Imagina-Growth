<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuándo pasó al perfil que quedó todo lo del absorbido (0.75.0, `MoveContactData`). Vacío: una unión de antes, que dejó el
 * chat, los leads o las citas atrás; la repara `igr:contacts:repair-merges`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_merges', function (Blueprint $table): void {
            $table->timestamp('data_moved_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('contact_merges', function (Blueprint $table): void {
            $table->dropIndex(['data_moved_at']);
            $table->dropColumn('data_moved_at');
        });
    }
};
