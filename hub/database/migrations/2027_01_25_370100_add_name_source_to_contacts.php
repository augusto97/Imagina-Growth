<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * El nombre del perfil de WhatsApp (0.36.3, `App\Domain\Contacts\Support\ContactName`): Meta e Imagina Whats mandan
 * con cada mensaje el nombre que la persona puso en su WhatsApp. Llena el contacto sin nombre y queda marcado como
 * provisional (`whatsapp_profile`), así el nombre de un pedido, un formulario o el que escribe el equipo lo reemplaza.
 * Null = un nombre de verdad o ninguno. No es un dato personal: solo dice de dónde salió el nombre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('name_source', 24)->nullable()->after('name_prefix_bidx');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('name_source');
        });
    }
};
