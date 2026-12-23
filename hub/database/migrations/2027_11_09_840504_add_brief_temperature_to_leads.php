<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El interés que el lead dijo en el chat (0.84.0, K19), junto a su ficha: la ficha va cifrada, así que «Hoy» tenía que traer
 * y descifrar los leads para saber cuáles están calientes, y por eso miraba solo los 1.000 más recientes. Es una palabra
 * (hot, warm o cold), no un dato personal. El modelo la llena al guardar la ficha; aquí, la de los leads que ya la tenían.
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'brief_temperature')) {
            Schema::table('leads', function (Blueprint $table): void {
                $table->string('brief_temperature', 8)->nullable()->after('brief_updated_at');
            });
        }
        DB::table('leads')->whereNotNull('brief')->whereNull('brief_temperature')->select(['id', 'brief'])->chunkById(self::CHUNK, function ($leads): void {
            $ids = [];
            foreach ($leads as $lead) {
                try {
                    $brief = json_decode((string) Crypt::decryptString((string) $lead->brief), true);
                } catch (Throwable) {
                    continue; // una ficha que ya no se puede leer no detiene la actualización
                }
                $value = $brief['temperature']['value'] ?? null;
                if (in_array($value, ['cold', 'warm', 'hot'], true)) {
                    $ids[$value][] = $lead->id;
                }
            }
            foreach ($ids as $value => $some) {
                DB::table('leads')->whereIn('id', $some)->update(['brief_temperature' => $value]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('brief_temperature'));
    }
};
