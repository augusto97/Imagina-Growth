<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que alguien del equipo dijo de los correos de una dirección (0.96.0, docs/diseno/correo-que-entra.md §3): «Este sí es un chat» o «No es un
 * chat». Vale para los que lleguen después. La dirección va cifrada; se encuentra por su índice ciego.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_mail_senders', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('address_bidx', 64);
            $table->text('address');                    // cifrada
            $table->string('goes_to', 8);               // chat | other
            $table->char('said_by', 26)->nullable();    // quién lo dijo
            $table->timestamps();
            $table->unique(['workspace_id', 'address_bidx']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_mail_senders');
    }
};
