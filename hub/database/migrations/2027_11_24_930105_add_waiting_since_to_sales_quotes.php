<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Desde cuándo espera respuesta una cotización (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1): lo último que el negocio hizo con ella para el
 * cliente. Vacío si no espera nada, o si el cliente preguntó algo y falta que le contesten. Lo escribe `QuoteDesk`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_quotes', function (Blueprint $table) {
            $table->timestamp('waiting_since')->nullable()->after('sent_at');
            $table->index(['workspace_id', 'status', 'waiting_since'], 'sales_quotes_waiting');
        });
        DB::table('sales_quotes')->whereIn('status', ['sent', 'viewed'])->whereNotNull('sent_at')->update(['waiting_since' => DB::raw('GREATEST(sent_at, COALESCE(reminded_at, sent_at))')]);
    }

    public function down(): void
    {
        Schema::table('sales_quotes', function (Blueprint $table) {
            $table->dropIndex('sales_quotes_waiting');
            $table->dropColumn('waiting_since');
        });
    }
};
