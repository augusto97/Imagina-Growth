<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\UserDataHasher as H;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Audiencias de TikTok con la API de archivos de clientes (Customer File API, v1.3, 0.69.7). Antes se usaba la
 * Streaming API (`segment/*`), que TikTok reserva a socios de audiencias y a anunciantes de mucho volumen (lista
 * de permitidos); para un anunciante directo TikTok indica esta:
 *
 *  1. `dmp/custom_audience/file/upload/` (multipart): un CSV con los encabezados `email_SHA256,phone_SHA256`, una fila
 *     por persona (vacío lo que no tiene), `file_signature` = MD5 del archivo y `calculate_type` = `MULTIPLE_TYPES`.
 *     Devuelve `file_path`.
 *  2. `dmp/custom_audience/create/` con `file_paths` crea la audiencia (`custom_audience_id`). No hay audiencias
 *     vacías: por eso implementa `CreatesWithMembers`.
 *  3. `dmp/custom_audience/update/` con `action` = `APPEND` o `REMOVE` agrega o quita.
 *  4. `dmp/custom_audience/delete/` la borra, y `dmp/custom_audience/list/` dice si sigue en la cuenta (0.80.0).
 *
 * Límites de TikTok: 24 cambios por audiencia en 24 horas, de a uno (mientras procesa, responde 40002 «not
 * editable» y se reintenta en la próxima vuelta), hasta 48 horas para procesar, al menos 1.000 personas reconocidas y
 * 400 audiencias por anunciante. Los lotes son grandes (`batch_size.tiktok`) para gastar pocos cambios.
 * El token es el de la API de marketing (conexión de TikTok o `ads_access_token`): el del Administrador de eventos
 * solo sirve para los eventos del píxel.
 */
final class TikTokAudiences implements AudiencePlatform, CreatesWithMembers, DeletesAudiences
{
    /** Mínimo de TikTok para que una audiencia de archivo se pueda usar y cambiar. */
    public const MIN_MEMBERS = 1000;

    public const CALCULATE_TYPE = 'MULTIPLE_TYPES';

    /** Columnas del archivo en orden (TikTok no distingue mayúsculas en los encabezados). */
    public const COLUMNS = ['email' => 'email_SHA256', 'phone' => 'phone_SHA256'];

    public function platform(): Platform
    {
        return Platform::TikTok;
    }

    public function missing(AdDestination $destination): ?string
    {
        if ($destination->credential('advertiser_id') === null || $this->token($destination) === null) {
            return __('Para audiencias de TikTok falta el ID del anunciante y el acceso a la API de marketing: conecta TikTok en Conexiones (el token del Administrador de eventos solo sirve para los eventos).');
        }

        return null;
    }

    public function minimumMembers(): int
    {
        return max(1, (int) config('igr-audiences.tiktok.min_members', self::MIN_MEMBERS));
    }

    /** No se usa: la audiencia nace con su primer lote (`createWith`). */
    public function create(AdDestination $destination, AudienceSync $sync): array
    {
        return [new DeliveryResult(DeliveryResult::FAILED, 0, 'tiktok:needs_members', __('TikTok crea la audiencia junto con sus primeras personas.')), null];
    }

    public function createWith(AdDestination $destination, AudienceSync $sync, array $members): array
    {
        [$failed, $path] = $this->upload($destination, $members);
        if ($failed !== null || $path === null) {
            return [$failed ?? ErrorTranslator::connection('TikTok', 'file_path'), null];
        }
        $response = $this->post($destination, 'dmp/custom_audience/create/', [
            'advertiser_id' => (string) $destination->credential('advertiser_id'),
            'custom_audience_name' => mb_substr($sync->name, 0, 128),
            'file_paths' => [$path],
            'calculate_type' => self::CALCULATE_TYPE,
        ]);
        if ($response instanceof DeliveryResult) {
            return [$response, null];
        }
        $id = $response->json('data.custom_audience_id');
        if (self::ok($response) && (is_string($id) || is_int($id)) && (string) $id !== '') {
            return [DeliveryResult::delivered($response->status()), (string) $id];
        }

        return [ErrorTranslator::tiktok($response), null];
    }

    /** Una audiencia que ya no está en la cuenta cuenta como borrada. */
    public function delete(AdDestination $destination, string $audienceId): DeliveryResult
    {
        $response = $this->post($destination, 'dmp/custom_audience/delete/', [
            'advertiser_id' => (string) $destination->credential('advertiser_id'),
            'custom_audience_ids' => [$audienceId],
        ]);
        if ($response instanceof DeliveryResult) {
            return $response;
        }
        if (self::ok($response) || $this->gone($destination, $audienceId)) {
            return DeliveryResult::delivered($response->status());
        }

        return ErrorTranslator::tiktok($response);
    }

    public function add(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return $this->update('APPEND', $destination, $audienceId, $members);
    }

    public function remove(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return $this->update('REMOVE', $destination, $audienceId, $members);
    }

    public function identifiers(?string $email, ?string $phone, string $defaultCountry): array
    {
        return array_filter([
            'email' => H::hash(H::email($email)),
            'phone' => H::hash(H::phone($phone, $defaultCountry, Platform::TikTok)),
        ], fn ($v) => $v !== null);
    }

    /** @return positive-int */
    public function batchSize(): int
    {
        return max(1, (int) config('igr-audiences.batch_size.tiktok', 50000));
    }

    /**
     * El archivo que se sube: encabezados y una fila por persona, solo con hashes SHA-256 en hexadecimal.
     *
     * @param  list<array<string, string>>  $members
     */
    public static function csv(array $members): string
    {
        $lines = [implode(',', self::COLUMNS)];
        foreach ($members as $member) {
            $row = [];
            foreach (array_keys(self::COLUMNS) as $key) {
                $value = (string) ($member[$key] ?? '');
                // Solo un hash hexadecimal: nada más puede colarse en el archivo.
                $row[] = preg_match('/^[a-f0-9]{64}$/i', $value) === 1 ? strtolower($value) : '';
            }
            if (implode('', $row) !== '') {
                $lines[] = implode(',', $row);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /** @param list<array<string, string>> $members */
    private function update(string $action, AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        if ($members === []) {
            return DeliveryResult::delivered();
        }
        [$failed, $path] = $this->upload($destination, $members);
        if ($failed !== null || $path === null) {
            return $failed ?? ErrorTranslator::connection('TikTok', 'file_path');
        }
        $response = $this->post($destination, 'dmp/custom_audience/update/', [
            'advertiser_id' => (string) $destination->credential('advertiser_id'),
            'custom_audience_id' => $audienceId,
            'file_paths' => [$path],
            'action' => $action,
        ]);
        if ($response instanceof DeliveryResult) {
            return $response;
        }

        if (self::ok($response)) {
            return DeliveryResult::delivered($response->status());
        }
        $error = ErrorTranslator::tiktok($response);
        // TikTok no dice claro que la audiencia ya no existe: se busca en la cuenta antes de crearla otra vez (0.80.0).
        if ($error->status === DeliveryResult::FAILED && $this->gone($destination, $audienceId)) {
            return new DeliveryResult(DeliveryResult::FAILED, $response->status(), AudiencePlatform::GONE, (string) __('La audiencia ya no existe en TikTok. Se crea otra vez con las personas del grupo.'));
        }

        return $error;
    }

    /** TikTok contesta por la cuenta y la audiencia no está en la lista. Si no contesta, no se puede decir que se borró. */
    private function gone(AdDestination $destination, string $audienceId): bool
    {
        try {
            $response = Http::timeout(15)->withHeaders(['Access-Token' => (string) $this->token($destination)])->get($this->url('dmp/custom_audience/list/'), [
                'advertiser_id' => (string) $destination->credential('advertiser_id'),
                'custom_audience_ids' => json_encode([$audienceId]),
            ]);
        } catch (ConnectionException) {
            return false;
        }

        return self::ok($response) && $response->json('data.list') === [];
    }

    /**
     * Sube el archivo y devuelve su `file_path`.
     *
     * @param  list<array<string, string>>  $members
     * @return array{0: DeliveryResult|null, 1: string|null}
     */
    private function upload(AdDestination $destination, array $members): array
    {
        $csv = self::csv($members);
        try {
            $response = Http::timeout(120)->withHeaders(['Access-Token' => (string) $this->token($destination)])
                ->attach('file', $csv, 'igr-audiencia.csv', ['Content-Type' => 'text/csv'])
                ->post($this->url('dmp/custom_audience/file/upload/'), [
                    'advertiser_id' => (string) $destination->credential('advertiser_id'),
                    'file_signature' => md5($csv),
                    'calculate_type' => self::CALCULATE_TYPE,
                ]);
        } catch (ConnectionException $e) {
            return [ErrorTranslator::connection('TikTok', $e->getMessage()), null];
        }
        $path = $response->json('data.file_path');
        if (self::ok($response) && is_string($path) && $path !== '') {
            return [null, $path];
        }

        return [ErrorTranslator::tiktok($response), null];
    }

    /** @param array<string, mixed> $body */
    private function post(AdDestination $destination, string $path, array $body): Response|DeliveryResult
    {
        try {
            return Http::timeout(30)->withHeaders(['Access-Token' => (string) $this->token($destination)])->asJson()->post($this->url($path), $body);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('TikTok', $e->getMessage());
        }
    }

    private static function ok(Response $response): bool
    {
        return $response->successful() && (int) $response->json('code', -1) === 0;
    }

    /** Solo el token de la API de marketing (con la conexión, el de la conexión). */
    private function token(AdDestination $destination): ?string
    {
        return $destination->credential('ads_access_token');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('igr-audiences.tiktok.api_url'), '/').'/'.$path;
    }
}
