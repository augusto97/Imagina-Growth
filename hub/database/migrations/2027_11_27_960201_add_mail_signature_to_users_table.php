<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La firma de cada persona al responder un correo (0.96.0, docs/diseno/correo-que-entra.md §4), cifrada: `{off?, name?, role?, phone?}`. Sin nada
 * guardado, se arma sola con su nombre y el del negocio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->text('mail_signature')->nullable());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('mail_signature'));
    }
};
