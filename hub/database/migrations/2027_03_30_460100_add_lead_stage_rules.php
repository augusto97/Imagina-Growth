<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * El agente por etapa del embudo (0.46.0, modulos.md M18): `lead_pipelines.stage_rules` guarda lo de cada etapa abierta
 * (qué hace la IA, las preguntas en orden, cuándo avanza y a los cuántos días un lead está quieto) y cuál cuenta como
 * «calificado» para Meta (`Services\Leads\Support\StageRules`). Va aparte de `stages` para que editar las etapas no lo
 * pierda. `leads.qualified_conversion_at` dice que el aviso de lead calificado (`QualifiedLead`) ya salió, una vez por
 * lead (`Jobs\SendQualifiedLead`). Sin datos personales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_pipelines', function (Blueprint $table) {
            $table->json('stage_rules')->nullable()->after('stages');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('qualified_conversion_at')->nullable()->after('offline_conversion_at');
        });
    }

    public function down(): void
    {
        Schema::table('lead_pipelines', function (Blueprint $table) {
            $table->dropColumn('stage_rules');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('qualified_conversion_at');
        });
    }
};
