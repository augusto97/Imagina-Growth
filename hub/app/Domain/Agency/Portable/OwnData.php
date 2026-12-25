<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use Illuminate\Support\Facades\DB;

/**
 * Lo propio de un negocio dentro de una pieza de la agencia (0.94.0, docs/diseno/para-la-agencia.md §2): su nombre, su sitio, sus
 * enlaces, teléfonos, correos, precios, horarios, dirección, equipo, imágenes y lo que descuenta. Nunca viaja a otro cliente.
 *
 * - **Al salir** (`neutral`), donde estaba queda una marca que se entiende: «Escríbenos al [teléfono]».
 * - **Al llegar** (`fill`), la marca se llena con lo de quien la recibe: el nombre, el sitio y el color, solos; lo demás, con lo que ese
 *   cliente ya tenía en el mismo lugar ({@see OwnValues}). Así una mejora no le borra su teléfono ni su enlace. Lo que no se sabe queda
 *   con su marca, se cuenta en `missing` y no se publica solo.
 *
 * Volver a exportar lo que llegó da las mismas marcas: por eso la huella de una pieza sin tocar es igual en todos los clientes.
 */
final class OwnData
{
    /** Súbela si cambia lo que se quita: un paquete guardado con una anterior se vuelve a limpiar al leerlo ({@see PortableCleaner}). */
    public const RULES = 1;

    public const BUSINESS = '[negocio]';

    public const SITE = '[sitio]';

    public const LINK = '[enlace]';

    public const EMAIL = '[correo]';

    public const PHONE = '[teléfono]';

    public const PRICE = '[precio]';

    public const DISCOUNT = '[descuento]';

    public const COUPON = '[cupón]';

    public const HOURS = '[horario]';

    public const ADDRESS = '[dirección]';

    public const PERSON = '[persona]';

    public const IMAGE = '[imagen]';

    /** Los colores de la marca no se ven escritos: siempre se llenan. */
    public const COLOR = '[color]';

    public const ON_COLOR = '[color-texto]';

    private const PATTERN = '/\[(?:negocio|sitio|enlace|correo|teléfono|precio|descuento|cupón|horario|dirección|persona|imagen|color|color-texto)\]/u';

    /** Campos que son una dirección, una imagen o un teléfono y nada más: sin con qué llenarlos quedan vacíos, no con la marca. */
    private const LINK_KEYS = ['url', 'href', 'link_url', 'cta_url'];

    private const IMAGE_KEYS = ['image_url', 'avatar_url', 'image', 'logo_url', 'src'];

    private const PHONE_KEYS = ['number', 'phone', 'whatsapp', 'phone_number'];

    /** Direcciones que no son de nadie: las que necesita un correo para verse. */
    private const NEUTRAL_HOSTS = ['www.w3.org', 'schemas.microsoft.com', 'schemas.openxmlformats.org', 'fonts.googleapis.com', 'fonts.gstatic.com'];

    private const EMAIL_AT = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    /** Lo mismo que quita `PiiScrubber`: 10 o más cifras con sus separadores. */
    private const PHONE_AT = '/(?<![\w.,$\/#-])\+?\d[\d\s().\-]{8,}\d(?![\w%])/u';

    private const PRICE_AT = '/(?<![\w.,$])(?:(?:US|COP|MXN|USD|EUR|Bs\.?)\s?\$?|\$|€)\s?\d(?:[\d.,]*\d)?(?:\s?(?:mil|millones|millón|k)\b)?(?:\s?(?:COP|MXN|USD|EUR|pesos|dólares)\b)?|(?<![\w.,$])\d(?:[\d.,]*\d)?\s?(?:mil\s|millones\sde\s)?(?:COP|MXN|USD|EUR|pesos|dólares|bolívares)\b/u';

    private const DAY = '(?:lunes|martes|mi[ée]rcoles|jueves|viernes|s[áa]bados?|domingos?|festivos)';

    private const TIME = '(?:(?:[01]?\d|2[0-3])(?::[0-5]\d)?\s?[ap]\.?\s?m\b\.?|(?:[01]?\d|2[0-3]):[0-5]\d)';

    /** Una dirección escrita en un texto, aunque no sea la de la ficha: «Cra. 15 # 93-60, local 5», «Av. Insurgentes Sur 1602». */
    private const STREET_AT = '/(?<![\p{L}\p{N}])(?:'
        .'(?:calle|cll?|carrera|cra|kra?|cr|avenida|avda|av|diagonal|diag|dg|transversal|transv|tv|circular|autopista)\.?\s?\d{1,3}\s?(?:[a-z]{1,2}(?![\p{L}\p{N}]))?(?:\s?bis)?(?:\s(?:sur|norte|este|oeste))?,?\s*'
        .'(?:#|no?\.|nro\.?|n[º°]|n[úu]mero)\s*\d{1,3}\s?(?:[a-z]{1,2}(?![\p{L}\p{N}]))?(?:\s?[-–]\s?\d{1,3})?'
        .'|(?:calle|carrera|avenida)\s\d{1,3}\s(?:con|y)\s(?:calle|carrera|avenida)\s\d{1,3}'
        .'|(?:calle|avenida|avda\.?|av\.|blvd\.?|boulevard|bulevar|calzada|calz\.|prolongaci[óo]n|prol\.)\s(?:(?:de|del|la|las|los|el|y)\s|(?-i:\p{Lu})[\p{L}.]*,?\s){1,6}(?:(?:#|no?\.|n[úu]m\.|n[úu]mero)\s?)?\d{1,5}(?![\p{L}\p{N}%])'
        .')(?:,?\s(?:local|piso|oficina|of\.|apto\.?|apartamento|consultorio|torre|bodega|interior|int\.)\s?[\p{L}\p{N}-]{1,5}(?![\p{L}\p{N}])){0,3}/iu';

    /**
     * @param  array<string, string>  $exact  texto => marca, del más largo al más corto
     * @param  list<string>  $hosts
     * @param  list<string>  $percents  los porcentajes que descuenta esta pieza («10»)
     */
    private function __construct(
        private readonly string $name,
        private readonly ?string $site,
        private readonly array $hosts,
        private readonly array $exact,
        /** @var list<string> los colores de su marca: el de hoy y los que tuvo */
        private readonly array $colors,
        private readonly string $paint,
        /** @var array<string, string> marca => lo de siempre de este negocio */
        public readonly array $known,
        private readonly array $percents = [],
    ) {}

    /**
     * @param  array{names?: list<string>, addresses?: list<string>, hosts?: list<string>, colors?: list<string>}  $was  cómo se llamaba y dónde estaba
     *                                                                                                                   antes (`who`): cambiar de nombre no es cambiar la pieza
     */
    public static function of(Workspace $workspace, array $was = []): self
    {
        $profile = BusinessProfile::for($workspace);
        $exact = [];
        $add = function (string $text, string $mark, int $min) use (&$exact): void {
            $text = trim($text);
            if (mb_strlen($text) >= $min) {
                $exact[$text] ??= $mark;
            }
        };
        $add((string) $workspace->name, self::BUSINESS, 4);
        $add($profile['name'], self::BUSINESS, 4);
        $add($profile['address'], self::ADDRESS, 6);
        foreach ($was['names'] ?? [] as $name) {
            $add($name, self::BUSINESS, 4);
        }
        foreach ($was['addresses'] ?? [] as $address) {
            $add($address, self::ADDRESS, 6);
        }
        $contact = trim($profile['contact']);
        if (preg_match(self::EMAIL_AT, $contact) !== 1 && preg_match(self::PHONE_AT, $contact) !== 1) {
            $add($contact, self::ADDRESS, 6);
        }
        // El equipo: solo con nombre y apellido, que un nombre suelto («Sol») también es una palabra.
        $people = [
            ...DB::table('workspace_user')->join('users', 'users.id', '=', 'workspace_user.user_id')->where('workspace_user.workspace_id', $workspace->id)->pluck('users.name')->all(),
            ...DB::table('booking_staff')->where('workspace_id', $workspace->id)->pluck('name')->all(),
        ];
        foreach ($people as $person) {
            if (str_contains(trim((string) $person), ' ')) {
                $add((string) $person, self::PERSON, 5);
            }
        }
        $site = null;
        $hosts = array_fill_keys($was['hosts'] ?? [], true);
        foreach (Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNull('removed_at')->storeFirst()->toBase()->get(['url', 'host', 'domains']) as $row) {
            $site ??= rtrim((string) $row->url, '/');
            foreach ([(string) $row->host, (string) parse_url((string) $row->url, PHP_URL_HOST), ...array_map('strval', (array) json_decode((string) $row->domains, true))] as $host) {
                $host = (string) preg_replace('/^www\./', '', mb_strtolower(trim($host)));
                if (str_contains($host, '.')) {
                    $hosts[$host] = true;
                }
            }
        }
        $known = array_filter([
            self::PHONE => trim($profile['whatsapp']),
            self::ADDRESS => trim($profile['address']),
            self::EMAIL => preg_match(self::EMAIL_AT, $contact, $m) === 1 ? $m[0] : '',
        ], fn (string $v): bool => $v !== '');

        return new self(trim($profile['name']) !== '' ? trim($profile['name']) : trim((string) $workspace->name), $site, array_keys($hosts), self::longestFirst($exact),
            self::brandColors([BrandKit::colorOrFallback($workspace), ...($was['colors'] ?? [])]), BrandKit::colorOrFallback($workspace), $known);
    }

    /**
     * Cómo se llama y dónde está hoy, para reconocerlo después aunque cambie.
     *
     * @return array{names: list<string>, addresses: list<string>, hosts: list<string>, colors: list<string>}
     */
    public function who(): array
    {
        return ['names' => array_map(strval(...), array_keys($this->exact, self::BUSINESS, true)), 'addresses' => array_map(strval(...), array_keys($this->exact, self::ADDRESS, true)),
            'hosts' => array_values(array_map(strval(...), $this->hosts)), 'colors' => $this->colors];
    }

    /** Sin saber de qué negocio salió (una plantilla vieja de un cliente que ya no está): solo lo que se reconoce por su forma. */
    public static function unknown(): self
    {
        return new self('', null, [], [], self::brandColors([BrandKit::FALLBACK]), BrandKit::FALLBACK, []);
    }

    /**
     * Lo propio de una pieza en particular: el código de su cupón y los porcentajes que descuenta («10 % en tu primera compra» no puede
     * prometer lo de otro negocio).
     *
     * @param  list<string>  $codes
     * @param  list<float|int|string>  $percents
     */
    public function withDiscounts(array $codes, array $percents): self
    {
        $exact = $this->exact;
        foreach ($codes as $code) {
            if (mb_strlen(trim($code)) >= 3) {
                $exact[trim($code)] = self::COUPON;
            }
        }
        $numbers = [];
        foreach ($percents as $percent) {
            if (is_numeric($percent) && (float) $percent > 0 && (float) $percent <= 100) {
                $numbers[] = rtrim(rtrim(number_format((float) $percent, 2, '.', ''), '0'), '.');
            }
        }

        return new self($this->name, $this->site, $this->hosts, self::longestFirst($exact), $this->colors, $this->paint, $this->known, array_values(array_unique($numbers)));
    }

    /** El mismo valor sin lo propio de este negocio. */
    public function neutral(mixed $value): mixed
    {
        return $this->scan($value, fn (string $mark, string $found): string => $mark);
    }

    /** Lo propio que hay en un valor, en su orden, para llenar con ello lo que llega. */
    public function values(mixed $value): OwnValues
    {
        $found = [];
        $this->scan($value, function (string $mark, string $own) use (&$found): string {
            $found[$mark][] = $own;

            return $own;
        });

        return new OwnValues($found);
    }

    /**
     * El valor con lo de este negocio en lugar de las marcas: su nombre, su sitio y su color, siempre; lo demás, lo que tenía en el mismo
     * lugar (`$was`) o lo que dice «Tu marca y contacto». Lo que no se sabe queda contado en `$was->missing`.
     */
    public function fill(mixed $value, OwnValues $was, string $key = ''): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->fill($v, $was, is_string($k) ? $k : $key);
            }

            return $out;
        }
        if (! is_string($value) || ! str_contains($value, '[')) {
            return $value;
        }
        if ($key === 'editor_state' && ($json = self::json($value)) !== null) {
            return json_encode($this->fill($json, $was), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $alone = in_array($key, [...self::LINK_KEYS, ...self::IMAGE_KEYS, ...self::PHONE_KEYS], true) && preg_match('/^\[[^\[\]]+\]$/u', $value) === 1;

        return (string) preg_replace_callback(self::PATTERN, function (array $m) use ($was, $alone): string {
            $own = match ($m[0]) {
                self::BUSINESS => $this->name !== '' ? $this->name : $m[0],
                self::COLOR => $this->paint,
                self::ON_COLOR => BrandKit::textOn($this->paint),
                self::SITE => $this->site,
                default => $was->next($m[0]) ?? $this->known[$m[0]] ?? null,
            };
            if ($own !== null) {
                return $own;
            }
            $was->miss($m[0]);

            return $alone ? '' : $m[0];
        }, $value);
    }

    /** @param callable(string, string): string $on */
    private function scan(mixed $value, callable $on, string $key = ''): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->scan($v, $on, is_string($k) ? $k : $key);
            }
            // El color del texto sobre el de la marca sale del color: con otro, el blanco podría no leerse.
            if (is_string($value['accent'] ?? null) && in_array(strtoupper($value['accent']), $this->colors, true)
                && is_string($value['accent_text'] ?? null) && strcasecmp($value['accent_text'], BrandKit::textOn($value['accent'])) === 0) {
                $out['accent_text'] = $on(self::ON_COLOR, $value['accent_text']);
            }

            return $out;
        }

        return is_string($value) && $value !== '' ? $this->string($value, $on, $key) : $value;
    }

    /** @param callable(string, string): string $on */
    private function string(string $s, callable $on, string $key): string
    {
        if ($key === 'editor_state' && ($json = self::json($s)) !== null) {
            return (string) json_encode($this->scan($json, $on), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ][\d:.+\-Z]*)?$/', $s) === 1) {
            return $s; // una fecha
        }
        if (! str_contains($s, '{{')) {
            if (in_array($key, self::IMAGE_KEYS, true) && preg_match('#^(?:https?://|/|data:)#i', $s) === 1) {
                return $on(self::IMAGE, $s);
            }
            if (in_array($key, self::LINK_KEYS, true) && preg_match('#^(?:https?://|/|www\.)#i', $s) === 1) {
                return $on($this->isHome($s) ? self::SITE : self::LINK, $s);
            }
            if (in_array($key, self::PHONE_KEYS, true) && preg_match('/^\+?[\d\s().\-]{7,}$/', $s) === 1) {
                return $on(self::PHONE, $s);
            }
        }
        if (preg_match('/<[a-z!\/][^>]*>/i', $s) !== 1) {
            return $this->plain($s, $on, preg_match('/\p{L}/u', $s) === 1 && preg_match('/\s/u', $s) === 1);
        }
        // Un correo: en las etiquetas, sus direcciones; en lo que se lee, todo; en los estilos, solo las direcciones.
        $out = '';
        $styles = false;
        foreach (preg_split('/(<!--.*?-->|<[^>]*>)/s', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s] as $i => $part) {
            if ($i % 2 === 1) {
                $out .= $this->tag($part, $on);
                $styles = preg_match('/^<(?:mj-)?style\b/i', $part) === 1 || ($styles && preg_match('/^<\/(?:mj-)?style\b/i', $part) !== 1);
            } else {
                $out .= $styles ? $this->colors($this->addresses($part, $on, self::IMAGE), $on) : $this->plain($part, $on, true);
            }
        }

        return $out;
    }

    /** @param callable(string, string): string $on */
    private function tag(string $tag, callable $on): string
    {
        if (str_starts_with($tag, '<!--')) {
            return $this->colors($this->addresses($tag, $on, self::IMAGE), $on);
        }

        return (string) preg_replace_callback('/(\s)([a-zA-Z:_-]+)(\s*=\s*)("[^"]*"|\'[^\']*\')/s', function (array $m) use ($on): string {
            $name = strtolower($m[2]);
            $quote = $m[4][0];
            $v = substr($m[4], 1, -1);
            $v = match (true) {
                $v === '' => $v,
                in_array($name, ['alt', 'title', 'aria-label', 'content', 'summary'], true) => $this->plain($v, $on, true),
                in_array($name, ['src', 'srcset', 'background', 'background-url', 'poster', 'style'], true) => $this->colors($this->addresses($v, $on, self::IMAGE), $on),
                default => $this->plain($v, $on, false),
            };

            return $m[1].$m[2].$m[3].$quote.$v.$quote;
        }, $tag);
    }

    /**
     * Un texto. Lo que se reconoce por su forma y se puede confundir con un dato de la configuración (un teléfono, una hora, un precio)
     * solo se busca en lo que se lee (`$prose`).
     *
     * @param  callable(string, string): string  $on
     */
    private function plain(string $s, callable $on, bool $prose): string
    {
        $s = (string) preg_replace_callback(self::EMAIL_AT, fn (array $m): string => $on(self::EMAIL, $m[0]), $s);
        $s = $this->addresses($s, $on, self::LINK);
        if ($prose || preg_match('/^(?:tel:)?\+[\d\s().\-]{8,}$/', $s) === 1) {
            $s = self::outsideLiquid($s, fn (string $t): string => (string) preg_replace_callback(self::PHONE_AT, function (array $m) use ($on): string {
                // Un número con puntos de miles (1.232.100) es una cifra y «2026-12-24», una fecha.
                return preg_match('/^(?:\d{1,3}(?:\.\d{3})+|\d{4}-\d{2}-\d{2}.*)$/', trim($m[0])) === 1 ? $m[0] : $on(self::PHONE, $m[0]);
            }, $t));
        }
        if ($prose) {
            $s = self::outsideLiquid($s, function (string $t) use ($on): string {
                $t = (string) preg_replace_callback(self::hoursAt(), fn (array $m): string => $on(self::HOURS, $m[0]), $t);
                $t = (string) preg_replace_callback(self::PRICE_AT, fn (array $m): string => $on(self::PRICE, $m[0]), $t);
                foreach ($this->percents as $percent) {
                    $t = (string) preg_replace_callback('/(?<![\d.,])'.str_replace('\.', '[.,]', preg_quote($percent, '/')).'(?:[.,]0+)?\s?%/u', fn (array $m): string => $on(self::DISCOUNT, $m[0]), $t);
                }

                return $t;
            });
        }
        foreach ($this->exact as $text => $mark) {
            $text = (string) $text;
            // Dos palabras o más se reconocen escritas como sea; una sola, tal cual («Café» no es cualquier café).
            $s = (string) preg_replace_callback('/(?<![\p{L}\p{N}\[])'.preg_quote($text, '/').'(?![\p{L}\p{N}\]])/u'.(str_contains($text, ' ') ? 'i' : ''), fn (array $m): string => $on($mark, $m[0]), $s);
        }

        if ($prose) {
            $s = self::outsideLiquid($s, fn (string $t): string => (string) preg_replace_callback(self::STREET_AT, fn (array $m): string => $on(self::ADDRESS, $m[0]), $t));
        }

        return $this->colors($s, $on);
    }

    /**
     * Las direcciones de internet: la portada de su sitio es `[sitio]`, cualquier otra es suya (`$mark`).
     *
     * @param  callable(string, string): string  $on
     */
    private function addresses(string $s, callable $on, string $mark): string
    {
        $hosts = implode('|', array_map(fn (string $h): string => preg_quote($h, '~'), $this->hosts));
        $url = '(?:https?://|(?<![\w./@-])www\.|(?<![\w./@-])(?:wa\.me|api\.whatsapp\.com|instagram\.com|facebook\.com|tiktok\.com)/)(?:\{\{.*?\}\}|\{%.*?%\}|[^\s"\'<>(){}\[\]\\\\])+';
        $pattern = $hosts === '' ? '~'.$url.'~iu' : '~'.$url.'|(?<![\w@./-])(?:'.$hosts.')(?:/(?:\{\{.*?\}\}|[^\s"\'<>(){}\[\]\\\\])*)?(?![\w-])~iu';

        return (string) preg_replace_callback($pattern, function (array $m) use ($on, $mark): string {
            $found = rtrim($m[0], '.,;:!?');
            $rest = substr($m[0], strlen($found));
            // «https://wa.me/{{ tienda.whatsapp }}» ya sale con el de cada negocio.
            if (preg_match('~^(?:https?://)?(?:wa\.me|api\.whatsapp\.com)/[^?]*\{\{~i', $found) === 1 || in_array(mb_strtolower((string) parse_url($found, PHP_URL_HOST)), self::NEUTRAL_HOSTS, true)) {
                return $m[0];
            }

            return $on($mark === self::LINK && $this->isHome($found) ? self::SITE : $mark, $found).$rest;
        }, $s);
    }

    /** @param callable(string, string): string $on */
    private function colors(string $s, callable $on): string
    {
        return $this->colors === [] || ! str_contains($s, '#') ? $s
            : (string) preg_replace_callback('/(?:'.implode('|', $this->colors).')(?![0-9A-Fa-f])/i', fn (array $m): string => $on(self::COLOR, $m[0]), $s);
    }

    /** ¿Es la portada de su sitio? */
    private function isHome(string $url): bool
    {
        if ($url === '/') {
            return true;
        }
        $parts = parse_url(preg_match('#^https?://#i', $url) === 1 ? $url : 'https://'.$url);
        $host = is_array($parts) ? (string) preg_replace('/^www\./', '', mb_strtolower($parts['host'] ?? '')) : '';

        return in_array($host, $this->hosts, true) && trim($parts['path'] ?? '', '/') === '' && ! isset($parts['query']);
    }

    private static function outsideLiquid(string $s, callable $do): string
    {
        if (! str_contains($s, '{')) {
            return $do($s);
        }
        $out = '';
        foreach (preg_split('/(\{\{.*?\}\}|\{%.*?%\})/s', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s] as $i => $part) {
            $out .= $i % 2 === 1 ? $part : $do($part);
        }

        return $out;
    }

    /** «De lunes a viernes de 8 a. m. a 6 p. m.», «8:00 - 18:00», «de lunes a sábado». */
    private static function hoursAt(): string
    {
        $day = self::DAY;
        $days = "(?:de\s)?{$day}(?:\s(?:a|y|e)\s{$day})?";
        $time = self::TIME;
        $range = "(?:(?<!\d)\d{1,2}(?::[0-5]\d)?\s?(?:a|-|–|hasta)\s?(?:las\s)?)?{$time}(?:\s?(?:a|-|–|hasta)\s?(?:las\s)?{$time})?";

        return "/(?<![\p{L}\p{N}.,:$])(?:(?:{$days},?\s(?:de\s|desde\s|a\s)?(?:las\s)?)?{$range}(?![\p{L}\p{N}:])|(?:de\s)?{$day}\sa\s{$day}(?![\p{L}\p{N}]))/iu";
    }

    /**
     * Los colores de su marca que son un color: el negro, el blanco y los grises están en cualquier diseño.
     *
     * @param  list<string>  $all
     * @return list<string>
     */
    private static function brandColors(array $all): array
    {
        $out = [];
        foreach ($all as $hex) {
            if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m) === 1) {
                $rgb = array_map(hexdec(...), array_slice($m, 1));
                if (max($rgb) - min($rgb) >= 32) {
                    $out[] = strtoupper($hex);
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<mixed>|null */
    private static function json(string $s): ?array
    {
        $value = json_decode($s, true);

        return is_array($value) ? $value : null;
    }

    /**
     * @param  array<string, string>  $exact
     * @return array<string, string>
     */
    private static function longestFirst(array $exact): array
    {
        uksort($exact, fn (int|string $a, int|string $b): int => mb_strlen((string) $b) <=> mb_strlen((string) $a) ?: strcmp((string) $a, (string) $b));

        return $exact;
    }
}
