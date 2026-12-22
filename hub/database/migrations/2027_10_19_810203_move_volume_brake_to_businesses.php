<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 0.81.0 (modulos.md M21): lo que ya estaba frenado sigue frenado, ahora donde toca, y nadie queda frenado por actualizar.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Una cuenta frenada sin factura vencida lo estaba por volumen: el freno pasa a sus negocios con la misma fecha y la
        // siguiente revisión (cada hora) suelta a los que no se pasaron.
        $byVolume = DB::table('accounts')->whereIn('billing_status', ['grace', 'suspended'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('billing_invoices')->whereColumn('billing_invoices.account_id', 'accounts.id')->where('status', 'overdue'))
            ->get(['id', 'billing_status', 'grace_ends_at']);
        foreach ($byVolume as $account) {
            DB::table('workspaces')->where('account_id', $account->id)->where('status', '!=', 'closed')
                ->update(['usage_status' => $account->billing_status, 'usage_grace_ends_at' => $account->grace_ends_at]);
            DB::table('accounts')->where('id', $account->id)->update(['billing_status' => 'active', 'grace_ends_at' => null]);
        }

        // Antes la fecha de fin de la prueba no hacía nada: una que ya pasó queda sin fecha y se le avisa a la plataforma.
        DB::table('accounts')->whereNotNull('trial_ends_at')
            ->where(fn ($q) => $q->where('billing_status', '!=', 'trial')->orWhere('trial_ends_at', '<=', now()))
            ->update(['trial_ends_at' => null]);
    }

    public function down(): void
    {
        // El freno de un negocio vuelve a ser el de su cuenta (el más grave de los suyos).
        foreach (['grace', 'suspended'] as $status) {
            $rows = DB::table('workspaces')->where('usage_status', $status)->groupBy('account_id')
                ->selectRaw('account_id, MIN(usage_grace_ends_at) AS ends_at')->get();
            foreach ($rows as $row) {
                DB::table('accounts')->where('id', $row->account_id)->whereIn('billing_status', ['active', 'trial', 'grace'])
                    ->update(['billing_status' => $status, 'grace_ends_at' => $row->ends_at]);
            }
        }
    }
};
