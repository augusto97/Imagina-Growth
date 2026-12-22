<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\GoogleAccessToken;
use App\Domain\Measurement\Support\GoogleAdsHeaders;
use App\Domain\Measurement\Support\UserDataHasher as H;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Customer Match. La lista se crea con la API de Google Ads
 * (`customers/{id}/userLists:mutate`, `crmBasedUserList` CONTACT_INFO) y los
 * miembros se suben y se quitan con la **Data Manager API**
 * (`audienceMembers:ingest` y `audienceMembers:remove`), en SHA-256 hexadecimal,
 * con el consentimiento de datos y personalización que exige Google en el EEE
 * (aquí se declara concedido porque solo se suben contactos que lo permiten).
 *
 * 0.80.0: la lista también se borra (`userLists:mutate` con `remove`) y una consulta de Google Ads (`user_list`) dice si
 * sigue en la cuenta y qué parte reconoció Google (`match_rate_percentage`).
 * [verificar] con una cuenta real: nombres de campos, límites por petición y
 * la aceptación de los términos de Customer Match.
 */
final class GoogleAudiences implements AudiencePlatform, DeletesAudiences, RefreshesMembers, ReportsMatchRate
{
    /** El máximo que acepta Google Ads para una lista de Customer Match. */
    public const LIFESPAN_DAYS = 540;

    public function __construct(private readonly GoogleAccessToken $tokens) {}

    public function platform(): Platform
    {
        return Platform::Google;
    }

    /** Se vuelve a subir mucho antes de los 540 días, para que nadie se caiga de la lista mientras siga en el grupo. */
    public function refreshDays(): int
    {
        return max(1, min(self::LIFESPAN_DAYS - 30, (int) config('igr-audiences.refresh_days.google', 180)));
    }

    public function missing(AdDestination $destination): ?string
    {
        if ($destination->credential('ads_customer_id') === null || ! $destination->hasGoogleAuth('https://www.googleapis.com/auth/adwords') || ! $destination->hasGoogleAuth()) {
            return __('Para Customer Match falta conectar Google (Conexiones) y elegir la cuenta de Google Ads del destino.');
        }

        return null;
    }

    public function create(AdDestination $destination, AudienceSync $sync): array
    {
        $created = $this->createNamed($destination, mb_substr($sync->name, 0, 200));
        if ($created[0]->errorCode === 'google:NAME_ALREADY_USED') {
            // En la cuenta ya hay una lista con ese nombre (por ejemplo, al volver a una cuenta de antes, 0.80.0).
            return $this->createNamed($destination, mb_substr($sync->name, 0, 180).' · '.now()->format('Y-m-d H:i'));
        }

        return $created;
    }

    /** @return array{0: DeliveryResult, 1: string|null} */
    private function createNamed(AdDestination $destination, string $name): array
    {
        try {
            $response = $this->ads($destination, 'userLists:mutate', [
                'operations' => [['create' => [
                    'name' => $name,
                    'description' => __('Grupo de clientes sincronizado por Imagina Growth'),
                    // 540 días es el máximo de Customer Match (más es RangeError.TOO_HIGH); por eso los miembros se vuelven
                    // a subir cada tanto (SyncAudience, `igr-audiences.refresh_days`), 0.69.8.
                    'membershipLifeSpan' => self::LIFESPAN_DAYS,
                    'crmBasedUserList' => ['uploadKeyType' => 'CONTACT_INFO'],
                ]]],
            ]);
        } catch (ConnectionException $e) {
            return [ErrorTranslator::connection('Google', $e->getMessage()), null];
        } catch (RuntimeException $e) {
            return [ErrorTranslator::tokenFailure($e, 'google:auth'), null];
        }
        $resource = $response->json('results.0.resourceName');
        if (! $response->successful() || ! is_string($resource)) {
            return [ErrorTranslator::google($response, 'Google Ads'), null];
        }

        return [DeliveryResult::delivered($response->status()), (string) substr($resource, (int) strrpos($resource, '/') + 1)];
    }

    /** Una lista que ya no está en la cuenta cuenta como borrada. */
    public function delete(AdDestination $destination, string $audienceId): DeliveryResult
    {
        try {
            $response = $this->ads($destination, 'userLists:mutate', [
                'operations' => [['remove' => 'customers/'.$this->customer($destination).'/userLists/'.self::digits($audienceId)]],
            ]);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Google', $e->getMessage());
        } catch (RuntimeException $e) {
            return ErrorTranslator::tokenFailure($e, 'google:auth');
        }
        if ($response->successful() || $this->gone($destination, $audienceId)) {
            return DeliveryResult::delivered($response->status());
        }

        return ErrorTranslator::google($response, 'Google Ads');
    }

    public function matchRate(AdDestination $destination, string $audienceId): ?array
    {
        try {
            $response = $this->ads($destination, 'googleAds:search', [
                'query' => 'SELECT user_list.id, user_list.match_rate_percentage FROM user_list WHERE user_list.id = '.self::digits($audienceId),
            ]);
        } catch (ConnectionException|RuntimeException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $row = $response->json('results.0');
        if (! is_array($row)) {
            return ['found' => false, 'rate' => null];
        }
        $rate = $row['userList']['matchRatePercentage'] ?? null;

        return ['found' => true, 'rate' => is_numeric($rate) ? max(0, min(100, (int) $rate)) : null];
    }

    public function add(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return $this->members('audienceMembers:ingest', $destination, $audienceId, $members, true);
    }

    public function remove(AdDestination $destination, string $audienceId, array $members): DeliveryResult
    {
        return $this->members('audienceMembers:remove', $destination, $audienceId, $members, false);
    }

    public function identifiers(?string $email, ?string $phone, string $defaultCountry): array
    {
        return array_filter([
            'email' => H::hash(H::googleEmail($email)),
            'phone' => H::hash(H::phone($phone, $defaultCountry, Platform::Google)),
        ], fn ($v) => $v !== null);
    }

    /** @return positive-int */
    public function batchSize(): int
    {
        return max(1, (int) config('igr-audiences.batch_size.google', 10000));
    }

    /** @param list<array<string, string>> $members */
    private function members(string $method, AdDestination $destination, string $audienceId, array $members, bool $ingest): DeliveryResult
    {
        if ($members === []) {
            return DeliveryResult::delivered();
        }
        $body = array_filter([
            // Con una cuenta de administrador (MCC), la que da el acceso va en loginAccount, como en las conversiones.
            'destinations' => [array_filter([
                'operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => $this->customer($destination)],
                'loginAccount' => $this->loginCustomer($destination) !== '' ? ['accountType' => 'GOOGLE_ADS', 'accountId' => $this->loginCustomer($destination)] : null,
                'productDestinationId' => $audienceId,
            ])],
            'audienceMembers' => array_map(fn (array $m) => ['userData' => ['userIdentifiers' => array_values(array_filter([
                isset($m['email']) ? ['emailAddress' => $m['email']] : null,
                isset($m['phone']) ? ['phoneNumber' => $m['phone']] : null,
            ]))]], $members),
            'encoding' => 'HEX',
            'consent' => $ingest ? ['adUserData' => 'CONSENT_GRANTED', 'adPersonalization' => 'CONSENT_GRANTED'] : null,
            'termsOfService' => $ingest ? ['customerMatchTermsOfServiceStatus' => 'ACCEPTED'] : null,
        ], fn ($v) => $v !== null);
        $url = rtrim((string) config('igr-audiences.google.data_manager_url'), '/').'/'.$method;
        try {
            $response = Http::timeout(60)->withToken($this->tokens->for($destination))->asJson()->post($url, $body);
        } catch (ConnectionException $e) {
            return ErrorTranslator::connection('Google', $e->getMessage());
        } catch (RuntimeException $e) {
            return ErrorTranslator::tokenFailure($e, 'google:auth');
        }

        if ($response->successful()) {
            return DeliveryResult::delivered($response->status());
        }
        // Google no dice claro que la lista ya no existe: se le pregunta a Google Ads antes de crearla otra vez (0.80.0).
        if (in_array($response->status(), [400, 403, 404], true) && $this->gone($destination, $audienceId)) {
            return new DeliveryResult(DeliveryResult::FAILED, $response->status(), AudiencePlatform::GONE, (string) __('La audiencia ya no existe en Google Ads. Se crea otra vez con las personas del grupo.'));
        }

        return ErrorTranslator::google($response, 'Data Manager');
    }

    /** Google Ads contesta por la cuenta y la lista no está. Si no contesta, no se puede decir que se borró. */
    private function gone(AdDestination $destination, string $audienceId): bool
    {
        return ($this->matchRate($destination, $audienceId)['found'] ?? true) === false;
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ConnectionException
     * @throws RuntimeException sin acceso de Google
     */
    private function ads(AdDestination $destination, string $method, array $body): Response
    {
        return Http::timeout(30)->withToken($this->tokens->for($destination))->withHeaders(GoogleAdsHeaders::for($destination))->asJson()
            ->post(GoogleAdsHeaders::url('customers/'.$this->customer($destination).'/'.$method), $body);
    }

    private function customer(AdDestination $destination): string
    {
        return self::digits($destination->credential('ads_customer_id'));
    }

    private function loginCustomer(AdDestination $destination): string
    {
        return self::digits($destination->credential('ads_login_customer_id'));
    }

    private static function digits(?string $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }
}
