<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Lo que la agencia le cobra a cada cliente (0.94.0). Es de la cuenta de la agencia y no del negocio: por eso el cliente va en `client_id` y no en `workspace_id`. */
    public function up(): void
    {
        Schema::create('agency_client_prices', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('account_id', 26);
            $table->char('client_id', 26);                        // el negocio del cliente
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            $table->string('every', 10);                          // month | quarter | year
            $table->unsignedTinyInteger('day');                   // 1 a 31; en un mes más corto, el último
            $table->unsignedTinyInteger('month')->nullable();     // un mes en que se cobra (trimestre y año)
            $table->date('starts_on');
            $table->date('ends_on')->nullable();                  // desde ese día ya no vale
            $table->char('charged_month', 7)->nullable();         // «Ya le cobré»: el último mes marcado
            $table->date('told_on')->nullable();                  // el último cobro del que se avisó
            $table->timestamps();
            $table->unique(['account_id', 'client_id', 'starts_on']);
            $table->index('client_id');
            $table->index(['ends_on', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_client_prices');
    }
};
