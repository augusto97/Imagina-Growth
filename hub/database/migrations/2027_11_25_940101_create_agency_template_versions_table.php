<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Mejorar una vez y llevarlo a todos los clientes de la agencia (0.94.0, docs/diseno/para-la-agencia.md §2 y §7): cada «Guardar esta mejora»
 * es una versión de la plantilla. La 1 de las que ya existen se guarda la primera vez que se abre «Llevar a mis clientes»
 * (`Rollout\TemplateVersions`): se limpia de lo propio del negocio de donde salió, y eso no cabe en una migración.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_template_versions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('template_id', 26);
            $table->char('account_id', 26);
            $table->unsignedInteger('number');
            $table->longText('payload');                                // el paquete o el kit, sin lo propio de ningún negocio
            $table->longText('parts');                                  // {pieza: {parte: huella}}: con esto se compara sin volver a leer el paquete
            $table->char('hash', 40);
            $table->longText('changes')->nullable();                    // lo que cambió frente a la anterior, en palabras
            $table->char('source_workspace_id', 26)->nullable();        // de qué cliente se guardó: solo lo ve la agencia
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['template_id', 'number']);
            $table->index('account_id');
        });

        Schema::table('agency_templates', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1)->after('payload');
            $table->string('source_piece_id', 40)->nullable()->after('source_workspace_id'); // de qué pieza salió: ahí se mejora
        });
    }

    public function down(): void
    {
        Schema::table('agency_templates', fn (Blueprint $table) => $table->dropColumn(['version', 'source_piece_id']));
        Schema::dropIfExists('agency_template_versions');
    }
};
