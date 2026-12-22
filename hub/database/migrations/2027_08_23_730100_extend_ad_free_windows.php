<?php

declare(strict_types=1);

use App\Domain\Messaging\Support\AdFreeWindow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La ventana gratis de los anuncios de clic a WhatsApp dura 7 días, no 72 horas (0.73.0, modulos.md M07): las que siguen
 * abiertas se alargan hasta lo que da Meta, contado desde la misma respuesta que las abrió. Si el servidor tiene otra
 * duración en `IGR_META_FREE_ENTRY_HOURS`, no cambia nada.
 */
return new class extends Migration
{
    private const BEFORE = 72;

    public function up(): void
    {
        $hours = AdFreeWindow::hours() - self::BEFORE;
        if ($hours <= 0) {
            return;
        }
        // Todas las que se abrieron en los últimos 7 días, también las que ya se veían cerradas a las 72 horas.
        DB::update('UPDATE conversations SET ad_free_until = DATE_ADD(ad_free_until, INTERVAL ? HOUR) WHERE ad_free_until > ?', [$hours, now()->subHours($hours)]);
    }

    public function down(): void
    {
        // Sin vuelta atrás: la duración nueva es la que cobra Meta.
    }
};
