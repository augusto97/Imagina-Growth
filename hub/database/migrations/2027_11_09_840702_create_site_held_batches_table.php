<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los lotes que llegaron desde una dirección sin respuesta (0.84.0, docs/api-connector.md §4.5): eventos ya revisados, uno por
 * línea, comprimidos y cifrados (llevan datos de clientes). Se aplican, se descartan o vencen a los `igr.ingest.held_days` días.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_held_batches', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26)->index();
            $table->char('site_id', 26);
            $table->char('address_id', 26);
            $table->mediumText('payload');
            $table->unsignedInteger('events');
            $table->unsignedInteger('bytes');
            $table->timestamp('created_at');
            $table->index(['address_id', 'id'], 'site_held_batches_address');
            $table->index('created_at', 'site_held_batches_age');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_held_batches');
    }
};
