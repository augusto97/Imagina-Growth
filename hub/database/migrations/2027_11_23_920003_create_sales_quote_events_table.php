<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La historia de cada cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): solo se agrega. `snapshot` es la copia de lo que veía el
 * cliente en esa versión, cifrada: con ella se le muestra qué cambió, y la de la aceptación es la prueba de lo que aceptó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_quote_events', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('quote_id', 26);
            $table->string('kind', 12);
            $table->unsignedSmallInteger('version');
            $table->char('user_id', 26)->nullable();
            $table->json('data')->nullable();
            $table->mediumText('snapshot')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['quote_id', 'kind'], 'sales_quote_events_quote');
            $table->index(['workspace_id', 'kind', 'created_at'], 'sales_quote_events_kind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_quote_events');
    }
};
