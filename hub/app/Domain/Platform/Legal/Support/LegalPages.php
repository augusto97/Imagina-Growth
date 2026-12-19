<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Support;

use App\Domain\Platform\Branding\PlatformBrandStore;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Las páginas legales de la plataforma (0.42.0, docs/guias-conexiones.md §5): **la** forma de sus direcciones y de los
 * datos de la empresa que opera la plataforma (Plataforma → Ajustes → Páginas legales, `igr.legal`). Meta pide la URL de
 * la política de privacidad, la de los términos y la de borrado de datos al publicar la app; Google, la de privacidad y
 * la de términos en la pantalla de consentimiento.
 *
 * - `/legal/privacidad`, `/legal/terminos` y `/legal/borrado-de-datos` (con `?codigo=` para el estado de un pedido) las
 *   sirve siempre el hub. Si la empresa ya tiene las suyas (`privacy_url`, `terms_url`), las guías muestran esas.
 * - `/legal/meta/borrado` es la devolución de llamada de borrado de datos de la app de Meta (`MetaDataDeletionController`).
 */
final class LegalPages
{
    /** Países con texto propio (la ley que se cita); `other` usa un texto general. */
    public const COUNTRIES = ['CO', 'MX', 'VE', 'other'];

    public const PRIVACY_PATH = '/legal/privacidad';

    public const TERMS_PATH = '/legal/terminos';

    public const DELETION_PATH = '/legal/borrado-de-datos';

    public const META_CALLBACK_PATH = '/legal/meta/borrado';

    /**
     * La «Última actualización» de la política de privacidad (Y-m-d): el día en que cambió su texto. Quien cambie
     * `views/legal/privacy.blade.php` la actualiza. No es la de «Vigente desde» (`igr.legal.effective_date`).
     */
    public const PRIVACY_UPDATED = '2026-12-19';

    /** Los países de la Unión Europea en español, en minúsculas y sin tildes, para decir «la Unión Europea (Alemania)». */
    private const EU_COUNTRIES = [
        'alemania', 'austria', 'belgica', 'bulgaria', 'chequia', 'chipre', 'croacia', 'dinamarca', 'eslovaquia', 'eslovenia',
        'espana', 'estonia', 'finlandia', 'francia', 'grecia', 'hungria', 'irlanda', 'italia', 'letonia', 'lituania',
        'luxemburgo', 'malta', 'paises bajos', 'polonia', 'portugal', 'republica checa', 'rumania', 'suecia',
    ];

    public static function panel(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** La página de privacidad del hub (siempre existe). */
    public static function privacyPage(): string
    {
        return self::panel().self::PRIVACY_PATH;
    }

    public static function termsPage(): string
    {
        return self::panel().self::TERMS_PATH;
    }

    /** Las instrucciones de borrado; con un código, el estado de ese pedido. */
    public static function deletionPage(?string $code = null): string
    {
        return self::panel().self::DELETION_PATH.($code !== null ? '?codigo='.rawurlencode($code) : '');
    }

    public static function metaCallback(): string
    {
        return self::panel().self::META_CALLBACK_PATH;
    }

    /**
     * Lo que se registra en Meta y en Google: la página propia de la empresa si la puso, o la del hub.
     *
     * @return array{privacy_url: string, terms_url: string, deletion_url: string, deletion_callback_url: string}
     */
    public static function urls(): array
    {
        return [
            'privacy_url' => self::own('privacy_url') ?? self::privacyPage(),
            'terms_url' => self::own('terms_url') ?? self::termsPage(),
            'deletion_url' => self::deletionPage(),
            'deletion_callback_url' => self::metaCallback(),
        ];
    }

    /**
     * Quién opera la plataforma, para los textos. Sin razón social, el nombre de la marca; sin correo legal, el de
     * facturación o el remitente de la plataforma.
     *
     * @return array{name: string, email: string|null, address: string|null, country: string, effective_date: CarbonImmutable|null}
     */
    public static function company(): array
    {
        $country = (string) config('igr.legal.country', 'CO');

        return [
            'name' => self::text('igr.legal.company_name') ?? self::brandName(),
            'email' => self::contactEmail(),
            'address' => self::text('igr.legal.address'),
            'country' => in_array($country, self::COUNTRIES, true) ? $country : 'other',
            'effective_date' => self::effectiveDate(),
        ];
    }

    public static function contactEmail(): ?string
    {
        foreach (['igr.legal.contact_email', 'igr-plans.invoices.platform_email', 'mail.from.address'] as $key) {
            $email = self::text($key);
            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with($email, '@example.com')) {
                return $email;
            }
        }

        return null;
    }

    /** Si los datos mínimos están: un correo para ejercer los derechos (sin él, la página no dice a dónde escribir). */
    public static function ready(): bool
    {
        return self::contactEmail() !== null;
    }

    public static function brandName(): string
    {
        try {
            return PlatformBrandStore::name();
        } catch (Throwable) {
            return 'Imagina Growth';
        }
    }

    /**
     * La ley que se cita según el país de la empresa, quién la vigila y los plazos para responder **[validar con el
     * abogado]**.
     *
     * @return array{law: string, rights: string, deadlines: string|null, authority: string|null}
     */
    public static function law(string $country): array
    {
        return match ($country) {
            'CO' => [
                'law' => __('la Ley 1581 de 2012, el Decreto 1377 de 2013 (incorporado en el Decreto 1074 de 2015) y las demás normas de protección de datos personales de Colombia'),
                'rights' => __('conocer, actualizar y rectificar tus datos; pedir prueba de la autorización que diste; saber cómo se usan; revocar la autorización o pedir que se borren cuando no haya un deber legal o contractual de conservarlos; acceder a ellos gratis, y presentar quejas'),
                'deadlines' => __('Respondemos las consultas en 10 días hábiles (prorrogables 5 más) y los reclamos en 15 días hábiles (prorrogables 8 más), como manda la ley.'),
                'authority' => __('Si no quedas conforme, puedes acudir a la Superintendencia de Industria y Comercio (SIC).'),
            ],
            'MX' => [
                'law' => __('la Ley Federal de Protección de Datos Personales en Posesión de los Particulares y su normativa de México'),
                'rights' => __('acceder a tus datos, rectificarlos, cancelarlos u oponerte a su uso (derechos ARCO), y revocar tu consentimiento o limitar el uso de tus datos'),
                'deadlines' => __('Respondemos tu solicitud en un máximo de 20 días hábiles y, si procede, la hacemos efectiva en los 15 días hábiles siguientes.'),
                'authority' => __('Si no quedas conforme, puedes acudir a la autoridad de protección de datos de México.'),
            ],
            'VE' => [
                'law' => __('el artículo 28 de la Constitución de la República Bolivariana de Venezuela (habeas data) y las normas aplicables'),
                'rights' => __('acceder a tus datos, saber para qué se usan, pedir que se actualicen, rectifiquen o destruyan si son erróneos o afectan tus derechos, y revocar tu autorización'),
                'deadlines' => null,
                'authority' => null,
            ],
            default => [
                'law' => __('las normas de protección de datos personales que apliquen'),
                'rights' => __('acceder a tus datos, actualizarlos, rectificarlos, pedir que se borren, oponerte a su uso y revocar tu autorización'),
                'deadlines' => null,
                'authority' => null,
            ],
        };
    }

    /**
     * Dónde están los servidores y las copias de seguridad: **el** proveedor y su país (`igr.legal.hosting_provider` y
     * `hosting_country`, config/igr.php; Plataforma → Ajustes → Páginas legales). Lo usan la política de privacidad (§8 y
     * §9) y la guía de la política de los negocios (`hosting` del espacio de trabajo). `where` es lo que dice la
     * transferencia internacional: «la Unión Europea (Alemania)» o solo el país si no es de la Unión Europea.
     *
     * @return array{provider: string|null, country: string|null, where: string|null}
     */
    public static function hosting(): array
    {
        $country = self::text('igr.legal.hosting_country');
        $where = null;
        if ($country !== null) {
            $where = in_array(self::plain($country), self::EU_COUNTRIES, true)
                ? (string) __('la Unión Europea (:country)', ['country' => $country])
                : $country;
        }

        return ['provider' => self::text('igr.legal.hosting_provider'), 'country' => $country, 'where' => $where];
    }

    public static function privacyUpdated(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', self::PRIVACY_UPDATED) ?: CarbonImmutable::today();
    }

    /** Los días para cumplir un pedido de borrado. */
    public static function deletionDays(): int
    {
        return max(1, (int) config('igr.legal.deletion_days', 30));
    }

    private static function effectiveDate(): ?CarbonImmutable
    {
        $raw = self::text('igr.legal.effective_date');
        if ($raw === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $raw) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function own(string $key): ?string
    {
        $url = self::text("igr.legal.{$key}");

        return $url !== null && str_starts_with($url, 'https://') ? $url : null;
    }

    /** «República Checa» → «republica checa». */
    private static function plain(string $value): string
    {
        $value = mb_strtolower(trim($value));

        return (string) preg_replace('/\s+/', ' ', strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']));
    }

    private static function text(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
