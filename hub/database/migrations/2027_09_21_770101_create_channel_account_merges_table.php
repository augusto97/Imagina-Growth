<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La constancia de unir las dos cuentas de un mismo número o página (0.77.0, `JoinSplitAccounts`): una fila por tanda, con los
 * IDs de lo que pasó, para poder deshacerlo. Las une `igr:channels:repair-splits` cada hora, por tandas; aquí no se mueve nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_account_merges', function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26)->index();
            $table->char('kept_id', 26);
            $table->char('dropped_id', 26)->index();
            $table->json('snapshot')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_account_merges');
    }
};
