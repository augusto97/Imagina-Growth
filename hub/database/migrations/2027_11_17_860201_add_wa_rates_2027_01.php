<?php

use App\Domain\Campaigns\Support\WaRateCard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Tarifas de WhatsApp vigentes desde el 1 de enero de 2027 (0.86.0; tabla oficial de Meta «USD rates effective Jan. 1,
 * 2027»): en Colombia la utilidad, la autenticación y el servicio pasan de 0,0008 a 0,0020 USD; en los demás mercados de
 * la tabla no cambia nada. Se cargan desde ya con su fecha: hasta ese día rigen las de octubre. Solo agrega las filas que
 * falten: una tarifa ya puesta a mano para esa fecha no se pisa.
 */
return new class extends Migration
{
    private const FROM = '2027-01-01';

    public function up(): void
    {
        foreach (WaRateCard::TABLES[self::FROM] as $market => $categories) {
            foreach ($categories as $category => $rate) {
                DB::table('wa_rates')->insertOrIgnore([
                    'country' => $market, 'category' => $category, 'effective_from' => self::FROM, 'rate_usd' => $rate, 'source_url' => WaRateCard::SOURCE_URL,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('wa_rates')->where('effective_from', self::FROM)->delete();
    }
};
