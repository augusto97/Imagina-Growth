<?php

declare(strict_types=1);

use App\Support\Pii\BlindIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Buscar a una persona por los últimos dígitos de su teléfono (0.78.0): el índice ciego de los cuatro últimos, junto al del
 * número completo. El modelo lo llena al guardar; aquí se llena el de las personas que ya estaban, por tandas y con una
 * sola actualización por tanda (sin tocar `updated_at`).
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        if (! Schema::hasColumn('contacts', 'phone_tail_bidx')) {
            Schema::table('contacts', function (Blueprint $table): void {
                $table->char('phone_tail_bidx', 16)->nullable()->after('phone_bidx');
                $table->index(['workspace_id', 'phone_tail_bidx']);
            });
        }
        DB::table('contacts')->whereNotNull('phone')->whereNull('phone_tail_bidx')->select(['id', 'workspace_id', 'phone'])
            ->chunkById(self::CHUNK, function ($contacts): void {
                $cases = '';
                $bindings = [];
                foreach ($contacts as $contact) {
                    try {
                        $tail = BlindIndex::phoneTail((string) $contact->workspace_id, (string) Crypt::decryptString((string) $contact->phone));
                    } catch (Throwable) {
                        continue; // un dato que ya no se puede leer no detiene la actualización
                    }
                    if ($tail !== null) {
                        $cases .= ' WHEN ? THEN ?';
                        array_push($bindings, $contact->id, $tail);
                    }
                }
                if ($bindings === []) {
                    return;
                }
                $ids = array_values(array_filter($bindings, fn (int $i): bool => $i % 2 === 0, ARRAY_FILTER_USE_KEY));
                DB::update('UPDATE contacts SET phone_tail_bidx = CASE id'.$cases.' END WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')',
                    [...$bindings, ...$ids]);
            });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'phone_tail_bidx']);
            $table->dropColumn('phone_tail_bidx');
        });
    }
};
