<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Avísame» de la pestaña «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5, `Actions\WatchQueue`): cada persona pide que se le
 * avise cuando haya tantos clientes esperando más de tantos minutos. La fila existe si está prendido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_queue_watches', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->unsignedSmallInteger('chats')->default(5);
            $table->unsignedSmallInteger('minutes')->default(15);
            $table->timestamp('notified_at')->nullable();   // el último aviso: como mucho uno por hora
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id'], 'inbox_queue_watches_person');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_queue_watches');
    }
};
