<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Models\ExcludedRegistryImport;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;

/**
 * Importa el registro de exclusión RNE (CRC, Colombia) o REPEP (PROFECO, México): cada teléfono del archivo queda
 * suprimido para WhatsApp y SMS (`rne`/`repep`), con la importación anotada y en el registro de actividad.
 *
 * Con topes (0.67.0, seguridad E13): el archivo se lee por trozos de 8 KB (antes, un archivo de una sola línea de
 * muchos MB se volvía un arreglo de millones de celdas en memoria), una celda de más de 64 caracteres no es un teléfono
 * y se leen hasta `igr-messaging.suppression.registry_max_rows` números o `registry_max_seconds` segundos, lo que pase
 * primero, para no pasar del tiempo de la petición (`truncated` si quedó archivo por leer: lo leído queda importado y la
 * pantalla pide partir el resto).
 */
final class ImportExcludedRegistry
{
    /** Lo más que se lee de una vez (una «línea» más larga se parte aquí, sin perder la celda partida). */
    private const READ_BYTES = 8192;

    private const CELL_MAX = 64;

    /** @var list<array<string, mixed>> */
    private array $batch = [];

    private int $added = 0;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @return array{rows: int, added: int, truncated: bool}|null null si el archivo no se puede abrir */
    public function handle(string $workspaceId, string $country, string $path, string $userId): ?array
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return null;
        }
        $reason = $country === 'CO' ? 'rne' : 'repep';
        $maxRows = max(1, (int) config('igr-messaging.suppression.registry_max_rows', 2_000_000));
        $deadline = microtime(true) + max(1, (int) config('igr-messaging.suppression.registry_max_seconds', 40));
        $this->batch = [];
        $this->added = 0;
        $rows = 0;
        $truncated = false;
        $carry = '';
        while (! $truncated && ($chunk = fgets($handle, self::READ_BYTES)) !== false) {
            $cells = preg_split('/[;,\t\r\n]/', $carry.$chunk) ?: [];
            // La última celda de un trozo sin fin de línea puede seguir en el siguiente: se guarda para unirla.
            $carry = str_ends_with($chunk, "\n") ? '' : (string) array_pop($cells);
            if (strlen($carry) > self::CELL_MAX) {
                $carry = '';
            }
            foreach ($cells as $cell) {
                if ($rows >= $maxRows || ($rows % 1000 === 0 && microtime(true) > $deadline)) {
                    $truncated = true;

                    break;
                }
                $rows += $this->cell($cell, $country, $workspaceId, $reason);
            }
        }
        if (! $truncated && $carry !== '' && $rows < $maxRows) {
            $rows += $this->cell($carry, $country, $workspaceId, $reason);
        }
        fclose($handle);
        $this->flush();

        $import = ExcludedRegistryImport::query()->create([
            'workspace_id' => $workspaceId, 'country' => $country, 'file_hash' => (string) hash_file('sha256', $path),
            'rows' => $rows, 'added' => $this->added, 'imported_by' => $userId, 'imported_at' => now(),
        ]);
        $this->audit->handle('suppression.registry_imported', $import, ['country' => $country, 'rows' => $rows, 'added' => $this->added], $workspaceId);

        return ['rows' => $rows, 'added' => $this->added, 'truncated' => $truncated];
    }

    /** Una celda: si es un teléfono del país, va al lote (WhatsApp y SMS) y cuenta 1; si no, 0. */
    private function cell(string $cell, string $country, string $workspaceId, string $reason): int
    {
        if (strlen($cell) > self::CELL_MAX) {
            return 0;
        }
        $digits = preg_replace('/[^\d+]/', '', $cell) ?? '';
        if (strlen(ltrim($digits, '+')) < 7) {
            return 0;
        }
        $e164 = Phone::toE164($digits, $country);
        if ($e164 === null) {
            return 0;
        }
        $bidx = BlindIndex::phone($workspaceId, $e164);
        foreach (['whatsapp', 'sms'] as $channel) {
            $this->batch[] = ['workspace_id' => $workspaceId, 'channel' => $channel, 'value_bidx' => $bidx, 'reason' => $reason, 'created_at' => now()];
        }
        if (count($this->batch) >= 1000) {
            $this->flush();
        }

        return 1;
    }

    private function flush(): void
    {
        if ($this->batch !== []) {
            $this->added += Suppression::query()->insertOrIgnore($this->batch);
            $this->batch = [];
        }
    }
}
