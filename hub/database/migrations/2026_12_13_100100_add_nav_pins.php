<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §3): «Fijar en el menú», por persona y espacio de trabajo. Las
 * herramientas de Estrategias que no se usan no salen en el menú; quien quiera verlas siempre las fija. Lista de claves
 * de `NavItem` (`App\Domain\Workspaces\Support\NavTools::KEYS`); null si no fijó nada. Va en la misma fila de la persona
 * que ya guarda si vio la bienvenida.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->json('nav_pins')->nullable()->after('welcome_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->dropColumn('nav_pins');
        });
    }
};
