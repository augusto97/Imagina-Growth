<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rotación del secreto sin perder el sitio (0.67.0, auditoría de seguridad G3): el secreto nuevo se guarda (cifrado)
 * antes de enviarlo. Si no se supo la respuesta del sitio, el hub acepta también ese secreto en lo que firma el sitio y
 * el reintento manda el mismo (el plugin 0.1.23 solo acepta repetir la misma rotación mientras la anterior está en curso).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->text('pending_secret')->nullable()->after('previous_secret_expires_at'); // cifrado
            $table->timestamp('pending_secret_at')->nullable()->after('pending_secret');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['pending_secret', 'pending_secret_at']);
        });
    }
};
