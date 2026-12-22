<?php

use App\Domain\Billing\Plans\PlanCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Planes de la 0.72.0 (estrategia.md §6, modulos.md M21):
 *
 * - `plans.metric = either`: la tienda se mide por pedidos (`included`) y los demás negocios por contactos activos
 *   (`included_contacts`).
 * - Agencias: `clients_included` negocios en el precio, cada uno más a `extra_client_*`, y la IA por consumo.
 * - Pago anual: `accounts.billing_cycle` y, en la factura, cuántos meses y cuántos negocios cubre.
 * - Los planes nuevos se crean si faltan y los de antes se archivan solo si nadie los editó en el panel: uno editado es
 *   una decisión de quien administra la plataforma. Las cuentas con un plan archivado lo conservan.
 */
return new class extends Migration
{
    /** Los planes de antes, como salieron de fábrica: [nombre, medida, incluidos, USD, COP]. */
    private const FORMER = [
        'tienda_inicio' => ['Tienda · Inicio', 'orders', 300, 49, 199000],
        'tienda_crece' => ['Tienda · Crece', 'orders', 1500, 149, 599000],
        'tienda_pro' => ['Tienda · Pro', 'orders', 6000, 349, 1399000],
        'servicios_inicio' => ['Servicios · Inicio', 'contacts', 1000, 39, 159000],
        'servicios_pro' => ['Servicios · Pro', 'contacts', 5000, 129, 519000],
        'agencia' => ['Agencia', 'orders', 6000, 299, 1199000],
    ];

    public function up(): void
    {
        $this->columns();

        foreach (['inicio', 'crecimiento', 'pro', 'agencias'] as $id) {
            PlanCatalog::ensure($id);
            // En una instalación nueva ya los creó `2026_11_24_000100`, sin las columnas que se acaban de agregar.
            DB::table('plans')->where('id', $id)->whereNull('included_contacts')->whereNull('clients_included')
                ->where('ai_by_consumption', false)->update(PlanCatalog::pricingColumns($id));
        }
        foreach (self::FORMER as $id => [$name, $metric, $included, $usd, $cop]) {
            DB::table('plans')->where('id', $id)->whereNull('archived_at')->where('name', $name)->where('metric', $metric)
                ->where('included', $included)->where('price_usd', $usd)->where('price_cop', $cop)
                ->update(['archived_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Cada tabla por separado y solo si falta: si la actualización se corta a la mitad, se puede volver a correr. */
    private function columns(): void
    {
        if (! Schema::hasColumn('plans', 'ai_by_consumption')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->unsignedInteger('included_contacts')->nullable()->after('included');
                $table->unsignedSmallInteger('clients_included')->nullable()->after('price_cop');
                $table->decimal('extra_client_usd', 10, 2)->nullable()->after('clients_included');
                $table->decimal('extra_client_cop', 14, 2)->nullable()->after('extra_client_usd');
                $table->boolean('ai_by_consumption')->default(false)->after('extra_client_cop');
            });
        }
        if (! Schema::hasColumn('accounts', 'billing_cycle')) {
            Schema::table('accounts', function (Blueprint $table) {
                $table->string('billing_cycle', 8)->default('monthly')->after('plan_id'); // monthly | annual
            });
        }
        if (! Schema::hasColumn('billing_invoices', 'months')) {
            Schema::table('billing_invoices', function (Blueprint $table) {
                $table->unsignedTinyInteger('months')->default(1)->after('period');
                $table->unsignedSmallInteger('businesses')->nullable()->after('months');
            });
        }
        if (! Schema::hasColumn('plan_change_requests', 'billing_cycle')) {
            Schema::table('plan_change_requests', function (Blueprint $table) {
                $table->string('billing_cycle', 8)->nullable()->after('to_plan');
            });
        }
    }

    public function down(): void
    {
        Schema::table('plan_change_requests', fn (Blueprint $table) => $table->dropColumn('billing_cycle'));
        Schema::table('billing_invoices', fn (Blueprint $table) => $table->dropColumn(['months', 'businesses']));
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('billing_cycle'));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn(['included_contacts', 'clients_included', 'extra_client_usd', 'extra_client_cop', 'ai_by_consumption']));
    }
};
