<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2):
 *
 * - `home_brief_states`: por persona y punto, cuándo lo vio y cuándo se le avisó, con la cifra que tenía: así se avisa una vez y vuelve
 *   solo si empeoró o pasó una semana.
 * - `home_brief_notices`: por persona, el día del último resumen de la mañana. Se aparta antes de enviar: nunca salen dos el mismo día.
 * - `home_brief_fixes`: por negocio y punto, el arreglo preparado: el texto que se escribió (una sola vez), quién lo aprobó y qué quedó hecho.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_brief_states', function (Blueprint $table) {
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->string('point_key', 120);                   // la clave del punto (`BriefPoint::$key`)
            $table->timestamp('seen_at')->nullable();           // la última vez que lo vio en el Inicio o en «Pregúntale a la IA»
            $table->timestamp('noticed_at')->nullable();        // la última vez que salió en el resumen de la mañana
            $table->decimal('noticed_value', 20, 4)->nullable(); // la cifra que tenía ese día
            $table->timestamp('updated_at')->nullable()->index();
            $table->primary(['workspace_id', 'user_id', 'point_key']);
        });

        Schema::create('home_brief_notices', function (Blueprint $table) {
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->date('sent_on');                            // en la fecha del negocio
            $table->timestamp('sent_at')->nullable();
            $table->primary(['workspace_id', 'user_id']);
        });

        Schema::create('home_brief_fixes', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('point_key', 120);
            $table->string('kind', 16);                         // campaign | answer | flow | flow_change
            $table->string('status', 16)->default('draft');     // draft | done | requested | undone
            $table->json('content')->nullable();                // lo que se escribió para el arreglo (el texto de la campaña)
            $table->json('result')->nullable();                 // qué quedó hecho y lo que hace falta para deshacerlo
            $table->char('prepared_by', 26)->nullable();
            $table->char('applied_by', 26)->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'point_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_brief_fixes');
        Schema::dropIfExists('home_brief_notices');
        Schema::dropIfExists('home_brief_states');
    }
};
