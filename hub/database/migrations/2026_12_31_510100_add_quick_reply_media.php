<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Respuestas rápidas completas (0.32.0, revisión de módulos C6):
 * - `quick_replies.attachment`: el archivo que sale con la respuesta (`{path, name, kind, mime, size}`; el catálogo en
 *   PDF, el QR de Nequi), en el disco privado bajo `inbox/{espacio}/quick/`.
 * - `quick_replies.location`: la ubicación del local (`{lat, lng, name?, address?}`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quick_replies', function (Blueprint $table) {
            $table->json('attachment')->nullable()->after('body');
            $table->json('location')->nullable()->after('attachment');
        });
    }

    public function down(): void
    {
        Schema::table('quick_replies', function (Blueprint $table) {
            $table->dropColumn(['attachment', 'location']);
        });
    }
};
