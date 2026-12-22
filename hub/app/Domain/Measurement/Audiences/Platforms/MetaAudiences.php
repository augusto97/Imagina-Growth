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
 * Meta Custom Audiences (Marketing API): `POST /act_{cuenta}/customaudiences`
 * crea la audiencia (subtype CUSTOM, customer_file_source USER_PROVIDED_ONLY) y
 * `POST|DELETE /{audiencia}/users` agrega o quita miembros con el esquema
 * multiclave [EMAIL, PHONE] en SHA-256, hasta 10.000 por petición.
 * [verificar] con una cuenta real: versión de la API, permisos ads_management y
 * la aceptación de los términos de audiencias personalizadas en la cuenta.
 *
 * 0.69.9: los errores de las audiencias tienen su texto (`ErrorTranslator::metaAudience`: términos sin aceptar con
 * el enlace de la cuenta, audiencia muy pequeña para sacar personas); una audiencia borrada en Meta responde
 * `AudiencePlatform::GONE` para que `SyncAudience` la vuelva a crear; borrarla en el hub la borra en Meta
 * (`DELETE /{audiencia}`).
 */
final class MetaAudiences implements AudiencePlatform, DeletesAudiences
{
    /** `errorCode` de un lote aceptado en el que Meta no pudo leer a algunas personas (`num_invalid_entries`). */
    public const INVALID_ENTRIES = 'meta:invalid_entries';

    public function platform(): Platform
    {
        return Platform::Meta;
    }

    public function missing(AdDestination $destination): ?string
    {
        if ($destination->credential('ad_account_id') === null || $this->token($destination) === null) {
            return __('Para audiencias de Meta falta la cuenta publicitaria: elígela en Conexiones → Meta, o pega su ID y un token con permiso ads_management en el destino.');
        }

        return null;
    }

    public function create(AdDestination $destination, AudienceSync $sync): array
    {
        $account = 'act_'.preg_replace('/^act_/', '', (string) $destination->credential('ad_account_id'));
        try {
            $response = Http::timeout(20)->withToken((string) $this->token($destination))->asForm()->post($this->url($account.'/customaudiences'), [
                'name' => mb_substr($sync->name, 0, 200),
                'subtype' => 'CUSTOM',
                'description' => __('Grupo de clientes sincronizado por Imagina Growth'),
                'customer_file_source' => 'USER_PROVIDED_ONLY',
            ]);
        } catch (ConnectionException $e) {
            return [ErrorTranslator::connection('Meta', $e->getMessage()), null];
        }
        $id = $response->json('id');

        return $response->successful() && is_string($id) ? [DeliveryResult::delivered($response->status()), $id] : [ErrorTranslator::metaAudience($response, $account), null];
    }

    public function delete(AdDestination $destination, string $audienceId): DeliveryResult
    {
        if ($this->token($destination) === null) {
            return new DeliveryResult(DeliveryResult::FAILED, 0, 'meta:no_token', (string) __('El destino ya no tiene el token de Meta para borrar la audiencia.'));
        }
        try {
            $response = Http::timeout(20)->withToken((string) $this->token($destination))->delete($this->url(rawurlencode($audienceId)));
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Meta', $e->getMessage());
        }
        if ($response->successful() || $this->isMissing($response)) {
            return DeliveryResult::delivered($response->status());
        }

        return ErrorTranslator::metaAudience($response, $destination->credential('ad_account_id'));
    }

    public function add(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return $this->users('post', $destination, $audienceId, $members);
    }

    public function remove(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return $this->users('delete', $destination, $audienceId, $members);
    }

    public function identifiers(?string $email, ?string $phone, string $defaultCountry): array
    {
        return array_filter([
            'email' => H::hash(H::email($email)),
            'phone' => H::hash(H::phone($phone, $defaultCountry, Platform::Meta)),
        ], fn ($v) => $v !== null);
    }

    /** @return positive-int */
    public function batchSize(): int
    {
        return max(1, (int) config('igr-audiences.batch_size.meta', 10000));
    }

    /** @param list<array<string, string>> $members */
    private function users(string $method, AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        if ($members === []) {
            return DeliveryResult::delivered();
        }
        $payload = [
            'schema' => ['EMAIL', 'PHONE'],
            'data' => array_map(fn (array $m) => [$m['email'] ?? '', $m['phone'] ?? ''], $members),
        ];
        $session = ['session_id' => random_int(1, 2 ** 53), 'batch_seq' => 1, 'last_batch_flag' => true, 'estimated_num_total' => count($members)];
        try {
            $response = Http::timeout(60)->withToken((string) $this->token($destination))->asJson()
                ->send(strtoupper($method), $this->url(rawurlencode($audienceId).'/users'), ['json' => ['payload' => $payload, 'session' => $session]]);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Meta', $e->getMessage());
        }
        if ($response->successful()) {
            $invalid = (int) $response->json('num_invalid_entries', 0);
            if ($invalid > 0) {
                // El lote cuenta (Meta lo aceptó), pero el dueño debe saber que algunas personas no se pudieron leer.
                return new DeliveryResult(DeliveryResult::DELIVERED, $response->status(), self::INVALID_ENTRIES, (string) __('Meta no pudo leer el correo o el teléfono de :n de :total personas del último lote; las demás quedaron en la audiencia.', [
                    'n' => number_format($invalid, 0, ',', '.'), 'total' => number_format((int) $response->json('num_received', count($members)), 0, ',', '.'),
                ]));
            }

            return DeliveryResult::delivered($response->status());
        }
        if ($this->isMissing($response) && $this->gone($destination, $audienceId)) {
            return new DeliveryResult(DeliveryResult::FAILED, $response->status(), AudiencePlatform::GONE, (string) __('La audiencia ya no existe en Meta. Se crea otra vez con las personas del grupo.'));
        }

        return ErrorTranslator::metaAudience($response, $destination->credential('ad_account_id'));
    }

    /** Meta dice «el objeto no existe o no tienes permiso» (100/33). */
    private function isMissing(Response $response): bool
    {
        return (int) $response->json('error.code') === 100 && (int) $response->json('error.error_subcode') === 33;
    }

    /**
     * ¿La audiencia se borró en Meta, o solo se perdió el permiso? Si el token todavía lee la cuenta publicitaria, la
     * audiencia que no se encuentra ya no está.
     */
    private function gone(AdDestination $destination, string $audienceId): bool
    {
        $account = 'act_'.preg_replace('/^act_/', '', (string) $destination->credential('ad_account_id'));
        try {
            $audience = Http::timeout(15)->withToken((string) $this->token($destination))->get($this->url(rawurlencode($audienceId)), ['fields' => 'id']);
            if ($audience->successful() || ! $this->isMissing($audience)) {
                return false;
            }

            return Http::timeout(15)->withToken((string) $this->token($destination))->get($this->url($account), ['fields' => 'id'])->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    private function token(AdDestination $destination): ?string
    {
        return $destination->credential('ads_access_token') ?? $destination->credential('access_token');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('igr-measurement.meta.graph_url'), '/').'/'.config('igr-measurement.meta.graph_version').'/'.$path;
    }
}
