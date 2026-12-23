<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * «Tus datos» en las páginas públicas de la agenda: la reserva (`BookingPageController`) y la compra de un paquete (0.83.0,
 * `PackagePageController`) piden lo mismo, con las mismas reglas y las mismas casillas. Lo que alguien escribe no prueba quién es.
 */
final class BookingContactForm
{
    /** Lo que viaja de una vista a la otra: de dónde llegó. */
    private const CARRY = ['aid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid', 'ttclid'];

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, list<string>>
     */
    public static function rules(array $settings): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => [$settings['require_phone'] ? 'required' : ($settings['require_email'] ? 'nullable' : 'required_without:email'), 'nullable', 'string', 'max:30'],
            'email' => [$settings['require_email'] ? 'required' : 'nullable', 'email', 'max:255'],
            'consent' => ['nullable', 'array'],
        ];
    }

    /** @return array<string, string> */
    public static function names(): array
    {
        return ['name' => __('nombre'), 'phone' => __('WhatsApp'), 'email' => __('correo')];
    }

    /**
     * La persona que escribió sus datos, con sus casillas de consentimiento.
     *
     * @param  array<string, mixed>  $settings
     *
     * @throws InvalidArgumentException el correo o el WhatsApp no sirven
     */
    public static function capture(Request $request, Workspace $workspace, ?Site $site, array $settings): Contact
    {
        $offered = array_column(app(PublicWidgetConfig::class)->legalConsents($workspace), 'channel');
        $consents = [];
        foreach ((array) $settings['consent_channels'] as $channel) {
            if (in_array($channel, $offered, true)) {
                $consents[(string) $channel] = (bool) ($request->input('consent.'.$channel) ?? false);
            }
        }
        [$first, $last] = self::splitName((string) $request->input('name'));

        return app(CaptureContact::class)->handle($workspace, $site, new CaptureInput(
            source: 'booking', email: self::clean($request->input('email')), phone: self::clean($request->input('phone')),
            firstName: $first, lastName: $last, anonymousId: self::aid($request->input('aid')), consents: $consents,
            pageUrl: $request->fullUrl(), ip: $request->ip(), userAgent: (string) $request->userAgent(),
        ))->contact;
    }

    /**
     * Las casillas que se le muestran, con su texto legal.
     *
     * @param  array<string, mixed>  $settings
     * @return list<array{channel: string, label: string, version: string}>
     */
    public static function consents(Workspace $workspace, array $settings): array
    {
        return array_values(array_filter(app(PublicWidgetConfig::class)->legalConsents($workspace), fn (array $text): bool => in_array($text['channel'], (array) $settings['consent_channels'], true)));
    }

    /** @return list<string> los canales cuyo dato escribió, para no nombrar otro (`TypedContact`) */
    public static function typed(Request $request): array
    {
        return array_keys(array_filter(['whatsapp' => self::clean($request->input('phone')), 'email' => self::clean($request->input('email'))]));
    }

    /** @return list<array{0: string, 1: string}> campos que viajan de una vista a la otra (UTM, aid y la vista previa) */
    public static function carry(Request $request, bool $preview = false): array
    {
        $out = [];
        foreach (self::CARRY as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '') {
                $out[] = [$field, mb_substr($value, 0, 200)];
            }
        }
        if ($preview) {
            $out[] = ['vista', (string) $request->query('vista')];
        }

        return $out;
    }

    /**
     * El primer error de cada campo.
     *
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, string>
     */
    public static function flat(array $errors): array
    {
        return array_map(fn (array $e) => (string) ($e[0] ?? ''), $errors);
    }

    public static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');

        return $value === '' ? null : $value;
    }

    /** @return array{0: string, 1: string|null} */
    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [''];

        return [(string) $parts[0], isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null];
    }

    private static function aid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f-]{36}$/i', $value) ? strtolower($value) : null;
    }
}
