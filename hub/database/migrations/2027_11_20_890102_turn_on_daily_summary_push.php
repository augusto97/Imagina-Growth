<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El resumen de la mañana también llega al celular (0.89.0, docs/avisos.md). Nadie lo recibe por sorpresa: solo se prende a los dueños y
 * administradores que ya lo recibían (por correo, como viene de fábrica, o por WhatsApp) y que ya tenían activos los avisos del celular en ese
 * negocio: el celular suscrito y al menos un tipo de aviso prendido ahí. A los demás les queda apagado; se elige en «Mis avisos».
 */
return new class extends Migration
{
    public function up(): void
    {
        $people = DB::table('workspace_user as m')->whereIn('m.role', ['owner', 'admin'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('push_subscriptions as p')->whereColumn('p.workspace_id', 'm.workspace_id')->whereColumn('p.user_id', 'm.user_id'))
            ->leftJoin('notice_preferences as n', fn ($join) => $join->on('n.workspace_id', '=', 'm.workspace_id')->on('n.user_id', '=', 'm.user_id'))
            ->get(['m.workspace_id', 'm.user_id', 'n.id', 'n.settings']);
        foreach ($people as $person) {
            $settings = (array) json_decode((string) ($person->settings ?? '{}'), true);
            $daily = (array) ($settings['daily_summary'] ?? []);
            // Lo que no eligió va como viene de fábrica: el correo del resumen y los avisos de citas y chats, prendidos; los de contactos, no.
            $receives = ($daily['email'] ?? true) === true || ($daily['whatsapp'] ?? false) === true;
            $onPhone = ($settings['appointments']['push'] ?? true) === true || ($settings['conversations']['push'] ?? true) === true || ($settings['leads']['push'] ?? false) === true;
            if (! $receives || ! $onPhone || array_key_exists('push', $daily)) {
                continue;
            }
            $settings['daily_summary'] = $daily + ['push' => true];
            if ($person->id !== null) {
                DB::table('notice_preferences')->where('id', $person->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
            } else {
                DB::table('notice_preferences')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $person->workspace_id, 'user_id' => $person->user_id,
                    'settings' => json_encode($settings), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Lo que cada persona eligió después no se distingue de lo que prendió esta migración: se queda como está.
    }
};
