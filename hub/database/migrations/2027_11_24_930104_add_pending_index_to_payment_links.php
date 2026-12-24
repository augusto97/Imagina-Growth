<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Los enlaces de un negocio que siguen sin pagarse, del más viejo al más nuevo (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', fn (Blueprint $table) => $table->index(['workspace_id', 'status', 'created_at'], 'payment_links_ws_status_created'));
    }

    public function down(): void
    {
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropIndex('payment_links_ws_status_created'));
    }
};
