<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El oficio que un negocio aplicó (0.89.0, docs/diseno/se-mantiene-solo.md §5.3): qué creó cada parte con su huella —para
 * volver a aplicarlo sin duplicar y deshacer solo lo que nadie tocó— y los datos que la persona escribió, cifrados. Una fila
 * vigente por negocio y oficio; al deshacerla, la siguiente vez es otra fila.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_kits', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('kit', 40);                      // la clave de resources/kits/<clave>.json
            $table->char('country', 2)->nullable();         // con qué textos se aplicó (los de México y Venezuela cambian)
            $table->json('created');                        // [{part, item, type, id, hash}]
            $table->longText('answers')->nullable();        // cifrado: los datos que escribió y lo que había antes
            $table->char('applied_by', 26)->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->char('undone_by', 26)->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'undone_at', 'applied_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_kits');
    }
};
