<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * El plan de $0 deja de ofrecerse (0.98.0): nadie lo ve al comparar planes ni lo puede elegir o pedir. La fila sigue porque es lo que
 * rige en una cuenta sin plan: quien ya la tenía entra igual que antes. Uno al que le pusieron precio no se toca.
 */
return new class extends Migration
{
    public function up(): void
    {
        $plan = fn () => DB::table('plans')->where('id', 'diagnostico')->where('price_usd', 0)->where(fn ($q) => $q->whereNull('price_cop')->orWhere('price_cop', 0));
        $plan()->where('name', 'Diagnóstico')->update(['name' => 'Sin plan']);
        $plan()->update(['public' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('plans')->where('id', 'diagnostico')->where('name', 'Sin plan')->update(['name' => 'Diagnóstico', 'public' => true]);
    }
};
