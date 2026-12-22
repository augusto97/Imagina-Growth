<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Los problemas del servidor que siguen abiertos (0.77.0, docs/despliegue.md §6): copias, colas y Horizon. Una fila por problema,
 * para avisar una vez cuando aparece y otra cuando se resuelve. Va en la base y no en la caché, que puede perderla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_alerts', function (Blueprint $table) {
            $table->string('key', 32)->primary();
            $table->string('reason', 32);
            $table->timestamp('since');
            $table->timestamp('notified_at')->nullable();
            // El último intento de mandar el correo: si falla, se vuelve a intentar con calma.
            $table->timestamp('tried_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_alerts');
    }
};
