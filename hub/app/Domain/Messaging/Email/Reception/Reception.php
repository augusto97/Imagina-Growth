<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Reception;

use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Platform\Settings\PlatformSettings;
use App\Domain\Platform\Settings\PlatformSettingsRuntime;
use App\Domain\Platform\Settings\SetupGuideValues;

/**
 * **Dónde** recibe correos la plataforma (0.96.0, docs/diseno/correo-que-entra.md §6; Plataforma → Ajustes → Correo que entra):
 *
 * - Con Amazon SES (`ReceivingSetup` lo prepara, `AmazonInbox` los trae) o con la otra puerta (`MailDoor`): cualquier servicio que entregue
 *   el correo entero, como Cloudflare.
 * - `ready()`: ya funciona, y los negocios pueden conectar el suyo. Se marca la primera vez que todo está bien (o que la puerta recibe algo)
 *   y vale para ese dominio y esa vía: si cambian, hay que prepararlo otra vez. Una falla de después no lo quita; de eso avisa la revisión de
 *   la instalación, y quien ya tiene su dirección la conserva.
 */
final class Reception
{
    public const AMAZON = 'amazon';

    public const DOOR = 'door';

    public const VIAS = [self::AMAZON, self::DOOR];

    /** Las regiones donde Amazon SES recibe correos (docs/diseno/correo-que-entra.md §6). En las demás solo envía. */
    public const REGIONS = ['us-east-1', 'us-east-2', 'us-west-1', 'us-west-2', 'af-south-1', 'ap-southeast-3', 'ap-south-1', 'ap-northeast-3', 'ap-northeast-2', 'ap-southeast-1',
        'ap-southeast-2', 'ap-northeast-1', 'ca-central-1', 'eu-central-1', 'eu-west-1', 'eu-west-2', 'eu-south-1', 'eu-west-3', 'eu-north-1', 'il-central-1', 'me-south-1', 'sa-east-1'];

    /** Todo lo que se crea en Amazon empieza así: el permiso se da una sola vez para todo ello y no toca lo demás de la cuenta. */
    public const PREFIX = 'igr-mail-';

    public static function via(): string
    {
        return config('igr-messaging.inbound_mail.via') === self::DOOR ? self::DOOR : self::AMAZON;
    }

    /** La región donde se recibe: la que se eligió para esto o, si no, la misma con la que se envía. */
    public static function region(): string
    {
        $own = trim((string) config('igr-messaging.inbound_mail.region'));

        return $own !== '' ? $own : trim((string) config('igr-messaging.ses.region'));
    }

    public static function receivesIn(string $region): bool
    {
        return in_array($region, self::REGIONS, true);
    }

    public static function ready(): bool
    {
        return Mailboxes::domain() !== null && config('igr-messaging.inbound_mail.ready_for') === self::mark();
    }

    /** ¿Algo de la plataforma no deja recibir? Lo dice la última revisión en Amazon o lo último que tocó la otra puerta. */
    public static function failing(): bool
    {
        if (self::via() === self::DOOR) {
            return MailDoor::state()['refused'] !== null;
        }

        return array_diff(array_column((array) (ReceivingSetup::lastResult()['steps'] ?? []), 'status'), ['ok', 'done', 'waiting']) !== [];
    }

    /** Para qué dominio y por dónde: si esto cambia, lo que estaba listo ya no lo está. */
    public static function mark(): string
    {
        return implode(':', self::via() === self::DOOR ? [self::DOOR, (string) Mailboxes::domain()] : [self::AMAZON, self::region(), (string) Mailboxes::domain()]);
    }

    /** Ya funciona. */
    public static function open(): void
    {
        if (Mailboxes::domain() !== null && ! self::ready()) {
            self::remember(['ready_for' => self::mark()]);
        }
    }

    /**
     * Lo que anota la app sola (no son campos de la pantalla). Queda en los ajustes de la plataforma, no en la caché: sin el tema de avisos o
     * el sitio de los correos, lo que llegue se rechazaría.
     *
     * @param  array<string, string|null>  $values
     */
    public static function remember(array $values): void
    {
        $keys = array_map(fn (string $k): string => 'inbound.'.$k, array_keys($values));
        app(PlatformSettings::class)->save(array_combine($keys, array_values($values)));
        app(PlatformSettingsRuntime::class)->refresh();
    }

    /** El que se propone: uno nuevo, para no tocar el correo que ya tenga el dominio de la plataforma. */
    public static function suggestedDomain(): ?string
    {
        $top = SetupGuideValues::topDomain(self::panelHost());

        return str_contains($top, '.') && filter_var($top, FILTER_VALIDATE_IP) === false ? 'entra.'.$top : null;
    }

    /** Por qué ese dominio no puede recibir, o null. Lo que ya reciba correo en otra parte lo dice `MailExchange`. */
    public static function problemWith(string $domain): ?string
    {
        $domain = strtolower(trim($domain));
        $links = parse_url((string) config('igr-messaging.links_url'), PHP_URL_HOST);
        $ingest = parse_url((string) config('igr.urls.ingest'), PHP_URL_HOST);
        if (in_array($domain, array_filter([self::panelHost(), $links, $ingest]), true)) {
            return __(':domain es la dirección del panel o de los enlaces de la plataforma: no puede recibir correos también. Usa un subdominio nuevo, por ejemplo :suggested.',
                ['domain' => $domain, 'suggested' => self::suggestedDomain() ?? 'entra.'.$domain]);
        }

        return str_contains($domain, '.') ? null : (string) __('Escribe el dominio completo, por ejemplo :suggested.', ['suggested' => self::suggestedDomain() ?? 'entra.tudominio.com']);
    }

    /** A dónde tiene que apuntar el registro MX del dominio. */
    public static function mxHost(?string $region = null): string
    {
        return 'inbound-smtp.'.($region ?? self::region()).'.amazonaws.com';
    }

    /** El nombre de lo nuestro en Amazon: con el dominio adentro, dos instalaciones en la misma cuenta no se estorban. */
    public static function name(string $more = ''): string
    {
        return self::PREFIX.substr(hash('sha256', $more.'|'.Mailboxes::domain()), 0, 12);
    }

    public static function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/webhooks/ses/inbound';
    }

    /** El tema de SNS que preparó la app: solo de ese se cree un aviso. */
    public static function topic(): ?string
    {
        return self::saved('topic_arn');
    }

    /** El sitio (bucket de S3) donde Amazon los deja. Nunca se toma del aviso. */
    public static function bucket(): ?string
    {
        return self::saved('bucket');
    }

    private static function saved(string $key): ?string
    {
        $value = trim((string) config('igr-messaging.inbound_mail.'.$key));

        return $value !== '' ? $value : null;
    }

    private static function panelHost(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }
}
