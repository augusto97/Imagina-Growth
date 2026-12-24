<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Support\SiteCapabilities;
use Illuminate\Support\HtmlString;

/**
 * Los pasos para pegar el código en cada plataforma (0.95.0, docs/diseno/en-cualquier-web.md §2.2): los mismos en la app y en la página para quien
 * maneja la web. Los textos van en `lang/es/web_guides.php`; aquí, la ayuda oficial de cada una y si se puede leer la respuesta de su aviso de cookies.
 */
final class WebGuide
{
    private const HELP = [
        'shopify' => 'https://help.shopify.com/en/manual/online-store/themes/theme-structure/extend/edit-theme-code',
        'tiendanube' => 'https://ayuda.tiendanube.com/es_ES/google-ads/como-instalar-google-tag-manager-en-mi-tiendanube',
        'wix' => 'https://support.wix.com/en/article/wix-editor-embedding-custom-code-on-your-site',
        'webflow' => 'https://help.webflow.com/hc/en-us/articles/33961357265299',
        'squarespace' => 'https://support.squarespace.com/hc/en-us/articles/205815928-Adding-custom-code-to-your-site',
        'tag_manager' => 'https://support.google.com/tagmanager',
    ];

    /** Su aviso de cookies no dice qué respondió la persona: vale lo que el negocio elija en la app. */
    private const MUTE = ['squarespace', 'tiendanube'];

    /** Ahí el código no se puede pegar: siempre lo carga Google Tag Manager, así que nunca se ve en la página (`WebInstall::throughTagManager`). */
    public const ONLY_TAG_MANAGER = ['tiendanube'];

    /** Las que se pueden elegir con la línea: todas y también WordPress, para quien no puede instalar plugins. */
    public const PLATFORMS = [...SiteCapabilities::SCRIPT_PLATFORMS, 'wordpress', 'woocommerce'];

    /** @return array{name: string, before: list<string>, steps: list<string>, after: list<string>, gone: string, help: string|null, reads_consent: bool, tag_manager: bool} */
    public static function for(string $platform): array
    {
        $key = self::key($platform);

        return [
            'name' => self::name($platform),
            'before' => self::texts($key, 'before'),
            'steps' => self::texts($key, 'steps'),
            'after' => self::texts($key, 'after'),
            'gone' => self::gone($platform),
            'help' => self::HELP[$key] ?? null,
            'reads_consent' => ! in_array($key, self::MUTE, true),
            'tag_manager' => in_array($key, self::ONLY_TAG_MANAGER, true),
        ];
    }

    /** @return array<string, array{name: string, before: list<string>, steps: list<string>, after: list<string>, gone: string, help: string|null, reads_consent: bool, tag_manager: bool}> todas, con Google Tag Manager */
    public static function all(): array
    {
        $all = [];
        foreach ([...SiteCapabilities::SCRIPT_PLATFORMS, 'wordpress', WebInstall::TAG_MANAGER] as $platform) {
            $all[$platform] = self::for($platform);
        }

        return $all;
    }

    public static function name(string $platform): string
    {
        return $platform === 'woocommerce' ? 'WooCommerce' : (string) __('web_guides.'.self::key($platform).'.name');
    }

    /** Por qué suele desaparecer ahí. */
    public static function gone(string $platform): string
    {
        return (string) __('web_guides.'.self::key($platform).'.gone');
    }

    /** Los textos de las guías como HTML: `**así**` va en negrita y `` `así` ``, tal cual se escribe. Todo lo demás, escapado. */
    public static function html(string $text): HtmlString
    {
        return new HtmlString((string) preg_replace(['~\*\*(.+?)\*\*~u', '~`(.+?)`~u'], ['<strong>$1</strong>', '<code>$1</code>'], e($text)));
    }

    /** WooCommerce se pega igual que WordPress; una que no conocemos, como una hecha a la medida. */
    private static function key(string $platform): string
    {
        return match (true) {
            $platform === 'woocommerce' => 'wordpress',
            in_array($platform, [...self::PLATFORMS, WebInstall::TAG_MANAGER], true) => $platform,
            default => 'other',
        };
    }

    /** @return list<string> */
    private static function texts(string $key, string $part): array
    {
        $texts = __('web_guides.'.$key.'.'.$part);

        return is_array($texts) ? array_values(array_map('strval', $texts)) : [];
    }
}
