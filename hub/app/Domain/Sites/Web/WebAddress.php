<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Addresses\StoreAddress;
use App\Support\Net\IpAddress;

/**
 * La dirección de una web como la escribe su dueño (0.95.0, docs/diseno/en-cualquier-web.md §2.1): copiada del navegador, dictada al celular o con
 * errores. Queda en `https://dominio`; si no es una web propia, dice qué es y dónde (`problem`, `where`) para ofrecer otra salida.
 *
 * Aquí no se abre nada: quién lee la página es `ReadPage`.
 */
final class WebAddress
{
    /** Una red social, un enlace de WhatsApp o la ficha de Google: ahí no se puede poner el chat. */
    public const SOCIAL = 'social';

    /** Una página dentro de la tienda de otro. */
    public const MARKETPLACE = 'marketplace';

    /** El panel donde se edita la web, no la web. */
    public const EDITOR = 'editor';

    /** Solo se ve desde el computador o la red de la persona. */
    public const PRIVATE = 'private';

    public const EMAIL = 'email';

    /** Falta algo: la terminación, o no parece una dirección. */
    public const INCOMPLETE = 'incomplete';

    private const SOCIALS = [
        'instagram.com' => 'Instagram', 'instagr.am' => 'Instagram', 'facebook.com' => 'Facebook', 'fb.com' => 'Facebook', 'fb.me' => 'Facebook', 'm.me' => 'Messenger',
        'tiktok.com' => 'TikTok', 'x.com' => 'X', 'twitter.com' => 'X', 'youtube.com' => 'YouTube', 'youtu.be' => 'YouTube', 'linkedin.com' => 'LinkedIn', 'pinterest.com' => 'Pinterest',
        'threads.net' => 'Threads', 'threads.com' => 'Threads', 't.me' => 'Telegram', 'wa.me' => 'WhatsApp', 'whatsapp.com' => 'WhatsApp', 'wa.link' => 'WhatsApp',
        'linktr.ee' => 'Linktree', 'beacons.ai' => 'Beacons', 'bio.link' => 'Bio Link', 'linkin.bio' => 'Linkin.bio',
        'g.page' => 'Google Maps', 'maps.app.goo.gl' => 'Google Maps', 'share.google' => 'Google',
    ];

    /** Van por su nombre y no por su dirección: cada una tiene una por país. */
    private const MARKETPLACES = [
        'mercadolibre' => 'Mercado Libre', 'mercadolivre' => 'Mercado Libre', 'amazon' => 'Amazon', 'etsy' => 'Etsy', 'ebay' => 'eBay', 'aliexpress' => 'AliExpress', 'falabella' => 'Falabella',
        'linio' => 'Linio', 'rappi' => 'Rappi', 'ubereats' => 'Uber Eats', 'pedidosya' => 'PedidosYa', 'olx' => 'OLX', 'airbnb' => 'Airbnb', 'booking' => 'Booking', 'tripadvisor' => 'Tripadvisor',
        'doctoralia' => 'Doctoralia', 'walmart' => 'Walmart',
    ];

    private const EDITORS = [
        'manage.wix.com' => 'Wix', 'editor.wix.com' => 'Wix', 'users.wix.com' => 'Wix', 'wix.com' => 'Wix', 'webflow.com' => 'Webflow', 'squarespace.com' => 'Squarespace', 'shopify.com' => 'Shopify',
        'tiendanube.com' => 'Tiendanube', 'wordpress.com' => 'WordPress.com', 'canva.com' => 'Canva', 'godaddy.com' => 'GoDaddy', 'hostinger.com' => 'Hostinger',
    ];

    private const MAILBOXES = ['gmail', 'hotmail', 'outlook', 'yahoo', 'live', 'icloud', 'msn', 'aol', 'proton', 'protonmail', 'me', 'gmx'];

    /** Las que presta la plataforma y donde Wix no deja pegar código: pide un dominio propio. */
    private const BORROWED = ['wixsite.com', 'editorx.io', 'wixstudio.com', 'wixstudio.io'];

    private function __construct(public readonly ?string $url, public readonly ?string $problem = null, public readonly ?string $where = null, public readonly ?string $suggestion = null) {}

    public static function read(string $text): self
    {
        $text = self::clean($text);
        if (preg_match('/^@[\w.]{2,40}$/u', $text) === 1) {
            return new self(null, self::SOCIAL, 'Instagram');
        }
        if (preg_match('/^(?:mailto:)?[^\s@\/]+@([^\s@\/]+\.[a-z]{2,24})$/iu', $text, $mail) === 1) {
            $domain = strtolower($mail[1]);

            return new self(null, self::EMAIL, null, in_array(explode('.', $domain)[0], self::MAILBOXES, true) ? null : $domain);
        }
        // Un nombre sin terminación, varias palabras o un número no son una dirección; el computador de la persona sí, pero solo la abre ella.
        $bare = strtolower((string) preg_replace('~^https?://~i', '', $text));
        if (preg_match('~^(?:localhost|[^/:?#]+\.(?:local|localhost|test|internal|lan))(?:[:/?#]|$)~', $bare) === 1) {
            return new self(null, self::PRIVATE);
        }
        $url = preg_match('~\s|^[a-z][a-z0-9+.\-]*://~i', $bare) === 1 ? null : StoreAddress::parse('https://'.$bare);
        if ($url === null) {
            return new self(null, self::INCOMPLETE);
        }
        if (IpAddress::isIp(trim($url->host, '[]'))) {
            return new self(null, IpAddress::isPublic(trim($url->host, '[]')) ? self::INCOMPLETE : self::PRIVATE);
        }
        if (preg_match('/^(?:[a-z0-9_](?:[a-z0-9\-_]{0,61}[a-z0-9_])?\.)+(?:xn--[a-z0-9\-]{2,59}|[a-z]{2,24})$/', $url->host) !== 1) {
            return new self(null, self::INCOMPLETE);
        }

        return self::elsewhere($url->host, $url->path) ?? new self('https://'.(preg_match('~^www\.~', $bare) === 1 ? 'www.' : '').$url->host.($url->port !== null ? ':'.$url->port : ''));
    }

    /** Sin `https://`, sin `www.` y con sus letras: `mipeña.com`. */
    public function label(): string
    {
        return self::labelOf((string) $this->url);
    }

    public static function labelOf(string $url): string
    {
        $address = StoreAddress::parse($url);
        if ($address === null) {
            return $url;
        }
        $host = str_contains($address->host, 'xn--') && function_exists('idn_to_utf8') ? idn_to_utf8($address->host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : $address->host;

        return ($host === false ? $address->host : $host).($address->port !== null ? ':'.$address->port : '').$address->path;
    }

    /** ¿Es la dirección prestada donde Wix no deja pegar código? */
    public function needsDomain(): bool
    {
        $host = (string) parse_url((string) $this->url, PHP_URL_HOST);
        foreach (self::BORROWED as $borrowed) {
            if (str_ends_with($host, '.'.$borrowed)) {
                return true;
            }
        }

        return false;
    }

    /** Lo que sobra o falta al escribirla: comillas, espacios que pone el teclado, comas y un `https://` a medias. */
    private static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', mb_scrub(mb_substr($text, 0, 2048))));
        // Dentro de una frase, la que empieza por `http`.
        if (str_contains($text, ' ') && preg_match('~https?://[^\s<>"«»]+~iu', $text, $found) === 1) {
            $text = $found[0];
        }
        $text = trim($text, " \t'\"`<>()[]«»“”‘’");
        $text = (string) preg_replace('/\s*([.\/:])\s*/u', '$1', $text);
        $text = (string) preg_replace('~^(?:h+t+p*s?\s*[:;]?/{1,3})+~i', 'https://', $text);
        $text = (string) preg_replace('~^/{2,}~', '', $text);
        // La coma está al lado del punto; lo mismo dos puntos seguidos o uno al final.
        [$host, $rest] = preg_match('~^((?:https?://)?[^/?#\s]+)(.*)$~us', $text, $m) === 1 ? [$m[1], $m[2]] : [$text, ''];
        $host = str_replace(',', '.', $host);
        $host = (string) preg_replace('/\.{2,}/', '.', $host);

        return rtrim($host, '.;:!').$rest;
    }

    private static function elsewhere(string $host, string $path): ?self
    {
        // El panel de Shopify dice cuál es la tienda.
        if ($host === 'admin.shopify.com' && preg_match('~^/store/([a-z0-9][a-z0-9\-]*)~', $path, $store) === 1) {
            return new self('https://'.$store[1].'.myshopify.com');
        }
        foreach (self::SOCIALS as $domain => $name) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return new self(null, self::SOCIAL, $name);
            }
        }
        if (preg_match('/^(?:maps\.)?google\.[a-z.]{2,6}$/', $host) === 1 || $host === 'goo.gl') {
            return new self(null, self::SOCIAL, 'Google Maps');
        }
        $labels = explode('.', $host);
        $name = self::MARKETPLACES[$labels[count($labels) - 2]] ?? (count($labels) > 2 && strlen($labels[count($labels) - 1]) === 2 && in_array($labels[count($labels) - 2], ['com', 'co', 'net', 'org'], true)
            ? self::MARKETPLACES[$labels[count($labels) - 3]] ?? null : null);
        if ($name !== null) {
            return new self(null, self::MARKETPLACE, $name);
        }
        foreach (self::EDITORS as $editor => $platform) {
            if ($host === $editor || (in_array($host, ['account.'.$editor, 'app.'.$editor, 'admin.'.$editor, 'accounts.'.$editor, 'my.'.$editor], true))) {
                return new self(null, self::EDITOR, $platform);
            }
        }

        return null;
    }
}
