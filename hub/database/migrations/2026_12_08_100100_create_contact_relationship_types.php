<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tipos de contacto propios del negocio para «¿Quién es?» (0.11.0, modulos.md M03): además de cliente, familia o
 * amigo, equipo y proveedor, cada espacio de trabajo crea los suyos (distribuidor, aliado, exalumno…) con su nombre,
 * ícono y lo que significa: si cuenta como negocio (leads, métricas, la bandeja normal), si recibe marketing, si la IA
 * le responde y si hay asignación automática y avisos. `contacts.relationship` guarda la `key` (`c_` + 10 letras).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_relationship_types', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('key', 16);
            $table->string('name', 60);
            $table->string('icon', 24)->default('tag');
            $table->boolean('is_business')->default(false);
            $table->boolean('marketing')->default(false);
            $table->boolean('ai_replies')->default(false);
            $table->boolean('alerts')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_relationship_types');
    }
};
