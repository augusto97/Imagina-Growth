<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que se le cayó a cada cliente de una agencia (0.87.0, docs/diseno/agente-pregunta-equipo.md §9, `Agency\Alerts`): una fila por
 * cliente, cosa y tema mientras siga caída, para contárselo a la agencia una vez, junto con lo de los demás, y otra cuando vuelve.
 *
 * `account_user.notices`: por dónde quiere cada persona de la agencia los avisos de «Clientes de tu agencia» (null: por todos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_alerts', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('account_id', 26);                       // la agencia a la que se le cuenta
            $table->char('workspace_id', 26);                     // el cliente al que le pasó
            $table->string('topic', 12);                          // channel | assistant | connection | leads | ai | site
            $table->string('subject', 40);                        // el ID público de lo que se cayó (cha_…, oac_…, las_…, aik_…, st_…)
            $table->string('state', 20);                          // el del aviso del negocio (ConnectionAlerts, SiteAlerts)
            $table->text('label');                                // cifrado: «WhatsApp +57 300…»
            $table->text('detail')->nullable();                   // cifrado: qué pasó y qué revisar
            $table->string('path', 160);                          // a dónde lleva dentro del cliente
            $table->string('open_key', 90)->nullable()->unique(); // cliente, tema y cosa mientras siga abierta: nunca dos a la vez
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('tell_at')->nullable();             // falta contarlo, desde esa hora: que se cayó (abierta) o que volvió (cerrada)
            $table->timestamp('told_at')->nullable();             // la última vez que se contó
            $table->timestamps();
            $table->index(['account_id', 'told_at']);
            $table->index(['workspace_id', 'topic', 'subject']);
            $table->index('closed_at');
            $table->index('tell_at');
        });
        Schema::table('account_user', function (Blueprint $table) {
            $table->json('notices')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('account_user', function (Blueprint $table) {
            $table->dropColumn('notices');
        });
        Schema::dropIfExists('agency_alerts');
    }
};
