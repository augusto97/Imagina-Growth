<?php

use App\Domain\Billing\Plans\PlanCatalog;
use Illuminate\Database\Migrations\Migration;

/*
 * Plan de entrada «Conversaciones» (estrategia.md §6, A1 de la revisión de 2026-12): WhatsApp, bandeja con el equipo,
 * agente con IA, clientes (personas, leads y agenda) y el resumen de lo que vendió. Los planes viven en la tabla y se
 * editan en Plataforma → Planes: esto solo lo crea desde `config/igr-plans.php` si falta (`PlanCatalog::ensure`), sin
 * tocar los demás planes ni uno «conversaciones» que el administrador ya haya creado o editado.
 */
return new class extends Migration
{
    public function up(): void
    {
        PlanCatalog::ensure('conversaciones');
    }

    public function down(): void
    {
        // El plan se queda: quitarlo dejaría sin plan a las cuentas que ya lo tienen.
    }
};
