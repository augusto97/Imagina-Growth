<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Los avisos con la app cerrada, uno por negocio (0.78.0): quien atiende dos negocios en el mismo navegador los activa en
 * cada uno. La clave única pasa de persona y navegador a negocio, persona y navegador. Tabla pequeña (una fila por
 * navegador de cada persona del equipo); lo que hay sigue valiendo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->unique(['workspace_id', 'user_id', 'endpoint_hash'], 'push_subscriptions_ws_user_endpoint_unique');
        });
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'endpoint_hash']);
        });
    }

    public function down(): void
    {
        // La clave de antes solo admite una por persona y navegador: queda la más nueva.
        DB::statement('DELETE p FROM push_subscriptions p JOIN push_subscriptions q ON q.user_id = p.user_id AND q.endpoint_hash = p.endpoint_hash AND q.id > p.id');
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->unique(['user_id', 'endpoint_hash']);
        });
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dropUnique('push_subscriptions_ws_user_endpoint_unique');
        });
    }
};
