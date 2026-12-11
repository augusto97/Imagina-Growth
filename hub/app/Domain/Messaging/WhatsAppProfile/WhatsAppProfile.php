<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WhatsAppProfile;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\MetaResumableUpload;
use App\Domain\Messaging\Support\MetaUploadFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * El perfil de empresa de un número de WhatsApp oficial y sus preguntas sugeridas (0.32.0, revisión de módulos C11),
 * leídos y guardados en Meta (Cloud API) con el token del número:
 *
 * - **Perfil:** `GET|POST /{phone-number-id}/whatsapp_business_profile` (`about`, `address`, `description`, `email`,
 *   `websites`, `vertical` y la foto con `profile_picture_handle`, el `h` de la carga reanudable de `MetaResumableUpload`).
 *   Meta no tiene un campo para el horario: la pantalla lo agrega a la descripción desde el horario del negocio.
 * - **Preguntas sugeridas** («ice breakers», hasta 4 de 80 caracteres): `GET /{phone-number-id}?fields=conversational_automation`
 *   y `POST /{phone-number-id}/conversational_automation`. Se reenvían `enable_welcome_message` y `commands` tal como
 *   estaban para no borrarlos. Tocar una llega como un mensaje de texto normal a la bandeja.
 *
 * El token va en `Authorization: Bearer …`, nunca en la URL ni en el registro.
 */
final class WhatsAppProfile
{
    public const ABOUT_MAX = 139;

    public const ADDRESS_MAX = 256;

    public const DESCRIPTION_MAX = 512;

    public const EMAIL_MAX = 128;

    public const WEBSITES_MAX = 2;

    public const WEBSITE_MAX = 256;

    public const PROMPTS_MAX = 4;

    public const PROMPT_MAX = 80;

    /** Foto: JPG o PNG de hasta 5 MB y al menos 192×192 (Meta recomienda 640×640). */
    public const PHOTO_MAX_BYTES = 5 * 1024 * 1024;

    public const PHOTO_MIN_SIDE = 192;

    public const PHOTO_TYPES = ['image/jpeg', 'image/png'];

    /** Las categorías de Meta que se ofrecen (sin las de apuestas, alcohol, medicamentos ni gobierno). */
    public const VERTICALS = [
        'OTHER', 'APPAREL', 'AUTO', 'BEAUTY', 'EDU', 'ENTERTAIN', 'EVENT_PLAN', 'FINANCE', 'GROCERY', 'HEALTH', 'HOTEL',
        'NONPROFIT', 'PROF_SERVICES', 'RESTAURANT', 'RETAIL', 'TRAVEL',
    ];

    private const FIELDS = 'about,address,description,email,profile_picture_url,websites,vertical';

    /** @return array<string, int> los topes, para la pantalla */
    public static function limits(): array
    {
        return [
            'about' => self::ABOUT_MAX, 'address' => self::ADDRESS_MAX, 'description' => self::DESCRIPTION_MAX,
            'email' => self::EMAIL_MAX, 'websites' => self::WEBSITES_MAX, 'website' => self::WEBSITE_MAX,
            'prompts' => self::PROMPTS_MAX, 'prompt' => self::PROMPT_MAX, 'photo_bytes' => self::PHOTO_MAX_BYTES,
            'photo_min_side' => self::PHOTO_MIN_SIDE,
        ];
    }

    /**
     * @return array{profile: array{about: string, address: string, description: string, email: string, websites: list<string>, vertical: string, photo_url: string|null}, prompts: list<string>}
     *
     * @throws WhatsAppProfileFailed
     */
    public function read(ChannelAccount $account): array
    {
        $profile = $this->call(fn () => $this->http($account)->get($this->url($account, 'whatsapp_business_profile'), ['fields' => self::FIELDS]), __('Meta no entregó el perfil del número'));
        $row = $profile->json('data.0');
        $row = is_array($row) ? $row : [];
        $str = fn (string $k): string => is_string($row[$k] ?? null) ? $row[$k] : '';
        $websites = array_values(array_filter((array) ($row['websites'] ?? []), 'is_string'));
        $photo = $str('profile_picture_url');

        return [
            'profile' => [
                'about' => $str('about'), 'address' => $str('address'), 'description' => $str('description'),
                'email' => $str('email'), 'websites' => $websites, 'vertical' => $str('vertical'),
                'photo_url' => str_starts_with($photo, 'https://') ? $photo : null,
            ],
            'prompts' => $this->automation($account)['prompts'],
        ];
    }

    /**
     * Guarda el perfil (sin la foto). Recibe los campos ya validados.
     *
     * @param  array{about: string, address: string, description: string, email: string, websites: list<string>, vertical: string}  $profile
     *
     * @throws WhatsAppProfileFailed
     */
    public function save(ChannelAccount $account, array $profile): void
    {
        $body = ['messaging_product' => 'whatsapp'] + $profile;
        if ($body['vertical'] === '') {
            unset($body['vertical']);
        }
        $this->call(fn () => $this->http($account)->post($this->url($account, 'whatsapp_business_profile'), $body), __('Meta no guardó el perfil'));
    }

    /**
     * Guarda las preguntas sugeridas sin tocar el saludo de bienvenida ni los comandos que ya tenía el número.
     *
     * @param  list<string>  $prompts
     *
     * @throws WhatsAppProfileFailed
     */
    public function savePrompts(ChannelAccount $account, array $prompts): void
    {
        $current = $this->automation($account);
        $body = ['enable_welcome_message' => $current['welcome'], 'prompts' => $prompts];
        if ($current['commands'] !== []) {
            $body['commands'] = $current['commands'];
        }
        $this->call(fn () => $this->http($account)->post($this->url($account, 'conversational_automation'), $body), __('Meta no guardó las preguntas sugeridas'));
    }

    /**
     * Sube la foto con la carga reanudable y la pone en el perfil.
     *
     * @throws WhatsAppProfileFailed
     */
    public function savePhoto(ChannelAccount $account, string $bytes, string $type, string $name): void
    {
        try {
            $handle = MetaResumableUpload::handle((string) $account->credential('access_token'), $bytes, $type, $name);
        } catch (MetaUploadFailed $e) {
            throw new WhatsAppProfileFailed(match ($e->reason) {
                MetaUploadFailed::NO_APP => __('La plataforma no tiene el ID de la app de Meta (Plataforma → Ajustes): sin él no se puede subir la foto.'),
                MetaUploadFailed::CONNECTION => __('Meta no respondió al subir la foto. Vuelve a intentarlo en un momento.'),
                default => __('Meta no recibió la foto: :msg', ['msg' => $e->getMessage()]),
            });
        }
        $this->call(fn () => $this->http($account)->post($this->url($account, 'whatsapp_business_profile'), [
            'messaging_product' => 'whatsapp', 'profile_picture_handle' => $handle,
        ]), __('Meta no puso la foto en el perfil'));
    }

    /**
     * @return array{welcome: bool, prompts: list<string>, commands: list<array<string, mixed>>}
     *
     * @throws WhatsAppProfileFailed
     */
    private function automation(ChannelAccount $account): array
    {
        $response = $this->call(fn () => $this->http($account)->get($this->url($account, ''), ['fields' => 'conversational_automation']), __('Meta no entregó las preguntas sugeridas'));
        $auto = $response->json('conversational_automation');
        $auto = is_array($auto) ? $auto : [];

        return [
            'welcome' => ($auto['enable_welcome_message'] ?? false) === true,
            'prompts' => array_values(array_filter((array) ($auto['prompts'] ?? []), fn ($p) => is_string($p) && trim($p) !== '')),
            'commands' => array_values(array_filter((array) ($auto['commands'] ?? []), 'is_array')),
        ];
    }

    /**
     * @param  callable(): Response  $request
     *
     * @throws WhatsAppProfileFailed
     */
    private function call(callable $request, string $what): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new WhatsAppProfileFailed(__(':what: Meta no respondió. Vuelve a intentarlo en un momento.', ['what' => $what]));
        }
        if (! $response->successful() || $response->json('success') === false) {
            $message = $response->json('error.error_user_msg') ?? $response->json('error.message');
            $detail = is_string($message) && $message !== '' ? $message : __('Meta respondió :status', ['status' => $response->status()]);
            throw new WhatsAppProfileFailed($what.': '.$detail);
        }

        return $response;
    }

    private function http(ChannelAccount $account): PendingRequest
    {
        return Http::withToken((string) $account->credential('access_token'))->acceptJson()->timeout(15);
    }

    private function url(ChannelAccount $account, string $edge): string
    {
        $path = (string) $account->credential('phone_number_id').($edge !== '' ? '/'.$edge : '');

        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.$path;
    }
}
