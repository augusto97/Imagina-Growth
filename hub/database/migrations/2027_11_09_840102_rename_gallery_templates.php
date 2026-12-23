<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * 0.84.0: las plantillas de la galería se instalaban con un nombre interno («Galería · recordatorio (WhatsApp)») y así salían en la
 * lista, en el calendario y al elegir un mensaje. Se corrigen las ya instaladas (y las copias de las campañas) que conservan ese
 * nombre exacto; las que alguien cambió se quedan como están. El nombre en Meta no cambia: sale de la clave, no del nombre.
 */
return new class extends Migration
{
    private const NAMES = [
        'bienvenida' => 'Bienvenida', 'promoción' => 'Promoción', 'novedad' => 'Novedad', 'recordatorio' => 'Recordatorio',
        'invitación a evento' => 'Invitación a un evento', 'saludo de temporada' => 'Saludo de temporada', 'encuesta' => 'Encuesta', 'reseña' => 'Pedir una reseña',
    ];

    public function up(): void
    {
        foreach (self::NAMES as $old => $new) {
            DB::table('templates')->whereIn('name', ["Galería · {$old}", "Galería · {$old} (WhatsApp)"])->update(['name' => $new]);
        }
    }

    public function down(): void {}
};
