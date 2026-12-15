<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

/**
 * Cómo se ve y cuándo sale el botón flotante del chat de la web y del botón de WhatsApp, y la ventana del chat (0.59.0,
 * docs/diseno/chat-web.md §8, plugin 0.1.21). Es **la** regla de esas opciones: los valores de fábrica (que son lo que
 * se veía antes, así un widget guardado antes no cambia), la limpieza que hace `WidgetValidator` y lo que publica
 * `widgets.json` (`publish`).
 *
 * Lo visual viaja como variables CSS (`vars`) que los paquetes del navegador solo aplican, con el valor de antes como
 * respaldo en su hoja de estilos: un valor de fábrica no se publica, y así `widgets.json` de un widget sin cambios es el
 * mismo de siempre. Los colores de texto los calcula el hub (`ReadableColor`) y las sombras y las fuentes salen de las
 * tablas de esta clase, nunca de lo que escribe el cliente.
 */
final class LauncherStyle
{
    /** Redondo con ícono, cuadrado redondeado con ícono o píldora con texto (`launcher`, la llave de siempre). */
    public const SHAPES = ['icon', 'rounded', 'label'];

    /** La sombra del botón; `medium` es la de siempre de cada uno (no se publica). */
    public const SHADOWS = [
        'none' => 'none',
        'soft' => '0 4px 12px rgba(0,0,0,.14)',
        'medium' => null,
        'strong' => '0 16px 40px rgba(0,0,0,.32),0 4px 12px rgba(0,0,0,.18)',
    ];

    /** Animación para llamar la atención: tres veces, a los `launcher_animation_delay` segundos, una vez por página. */
    public const ANIMATIONS = ['none', 'pulse', 'bounce', 'shake'];

    /** Cuándo aparece el botón: al cargar, a los N segundos o al bajar el N % de la página. */
    public const APPEAR = ['load', 'time', 'scroll'];

    /** Abrir el chat solo (solo en computador y una vez por sesión): nunca, a los N segundos o al bajar el N %. */
    public const AUTO_OPEN = ['off', 'time', 'scroll'];

    /** La cabecera del chat: degradado de la marca (la de siempre), un color o sin color (la del panel). */
    public const HEADERS = ['gradient', 'solid', 'plain'];

    /**
     * Fuentes del chat: la del sitio (la de siempre) o una pila de fuentes del sistema. Ninguna se descarga de otro
     * servidor (ni Google Fonts: le daría la IP del visitante a un tercero); «moderna» usa Poppins o Montserrat solo si el
     * sitio ya las carga.
     */
    public const FONTS = [
        'site' => null,
        'system' => 'system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif',
        'rounded' => 'ui-rounded,"SF Pro Rounded",Nunito,Quicksand,"Varela Round",system-ui,sans-serif',
        'geometric' => 'Poppins,Montserrat,"Avenir Next",Avenir,"Century Gothic",system-ui,sans-serif',
        'serif' => 'ui-serif,Georgia,Cambria,"Times New Roman",serif',
    ];

    /**
     * Íconos del botón del chat (trazos de 24×24 con relleno; `chat` es el de siempre). El navegador pinta el trazo que
     * publica el hub: sumar uno no pide actualizar el plugin.
     */
    public const ICONS = [
        'chat' => 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z',
        'bubble' => 'M12 3C6.5 3 2 6.6 2 11c0 2.4 1.3 4.6 3.4 6.1-.2 1.3-.8 2.6-1.9 3.6 2 0 3.9-.7 5.3-1.8.98.25 2.06.4 3.2.4 5.5 0 10-3.6 10-8.3S17.5 3 12 3z',
        'dots' => 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm4 6.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm4 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm4 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z',
        'lines' => 'M20 2H4a2 2 0 0 0-2 2v18l4-4h14a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2zM6 9h12v2H6zm8 5H6v-2h8zm4-6H6V6h12z',
        'forum' => 'M21 6h-2v9H6v2c0 .55.45 1 1 1h11l4 4V7c0-.55-.45-1-1-1zm-4 6V3c0-.55-.45-1-1-1H3c-.55 0-1 .45-1 1v14l4-4h10c.55 0 1-.45 1-1z',
        'help' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 17h-2v-2h2zm2.07-7.75-.9.92C13.45 12.9 13 13.5 13 15h-2v-.5c0-1.1.45-2.1 1.17-2.83l1.24-1.26c.37-.36.59-.86.59-1.41a2 2 0 0 0-4 0H8a4 4 0 0 1 8 0c0 .88-.36 1.68-.93 2.25z',
        'headset' => 'M12 1a9 9 0 0 0-9 9v7a3 3 0 0 0 3 3h3v-8H5v-2a7 7 0 0 1 14 0v2h-4v8h4v1h-7v2h6a3 3 0 0 0 3-3V10a9 9 0 0 0-9-9z',
        'sparkle' => 'M19 9l1.25-2.75L23 5l-2.75-1.25L19 1l-1.25 2.75L15 5l2.75 1.25zm-7.5.5L9 4 6.5 9.5 1 12l5.5 2.5L9 20l2.5-5.5L17 12zM19 15l-1.25 2.75L15 19l2.75 1.25L19 23l1.25-2.75L23 19l-2.75-1.25z',
    ];

    /** Tamaño del botón en px (alto; el redondo es igual de ancho). */
    public const SIZE = ['min' => 44, 'max' => 76];

    /** Separación del borde en px (la de siempre: 20). */
    public const OFFSET = ['min' => 8, 'max' => 160, 'default' => 20];

    public const ANIMATION_DELAY = ['min' => 0, 'max' => 120, 'default' => 5];

    /** Segundos (`time`) o porcentaje de la página (`scroll`) de «aparece» y «abrir solo». */
    public const AFTER_SECONDS = ['min' => 0, 'max' => 600, 'default' => 5];

    public const AFTER_PERCENT = ['min' => 1, 'max' => 100, 'default' => 30];

    /** La ventana del chat: ancho, alto y esquinas en px (los de siempre: 384 × 640 y 20). */
    public const WIDTH = ['min' => 320, 'max' => 480, 'default' => 384];

    public const HEIGHT = ['min' => 440, 'max' => 760, 'default' => 640];

    public const RADIUS = ['min' => 0, 'max' => 28, 'default' => 20];

    /**
     * Los valores de fábrica de cada tipo: lo que se veía antes de la 0.59.0.
     *
     * @return array<string, mixed>
     */
    public static function defaults(string $kind): array
    {
        $common = [
            'launcher_size' => $kind === 'web_chat' ? 60 : 56,
            'launcher_bg' => null, 'launcher_fg' => null,
            'launcher_shadow' => 'medium',
            'launcher_animation' => 'none', 'launcher_animation_delay' => self::ANIMATION_DELAY['default'],
            'offset_bottom' => self::OFFSET['default'], 'offset_side' => self::OFFSET['default'],
            'mobile_position' => null, 'mobile_offset_bottom' => null, 'mobile_offset_side' => null,
            'appear' => 'load', 'appear_after' => self::AFTER_SECONDS['default'],
        ];
        if ($kind !== 'web_chat') {
            return ['launcher' => 'label'] + $common;
        }

        return ['launcher' => 'icon', 'launcher_icon' => 'chat', 'launcher_image_url' => null] + $common + [
            'launcher_badge' => true,
            'panel_width' => self::WIDTH['default'], 'panel_height' => self::HEIGHT['default'], 'panel_radius' => self::RADIUS['default'],
            'font' => 'site',
            'header' => 'gradient', 'header_color' => null, 'header_color2' => null, 'header_always' => false,
            'visitor_bubble' => null, 'agent_bubble' => null,
            'auto_open' => 'off', 'auto_open_after' => self::AFTER_SECONDS['default'] * 2,
        ];
    }

    /**
     * Limpia lo que llega del editor o de la API: los números se ajustan a su rango, una opción desconocida vuelve a la
     * de fábrica y un color que no es `#RRGGBB` o una imagen que no es https son un error (`$error(llave, mensaje)`).
     *
     * @param  array<string, mixed>  $d
     * @param  callable(string, string): void  $error
     * @return array<string, mixed>
     */
    public static function clean(string $kind, array $d, callable $error): array
    {
        $def = self::defaults($kind);
        $int = static fn (mixed $v, array $range, int $fallback): int => max($range['min'], min($range['max'], is_numeric($v) ? (int) round((float) $v) : $fallback));
        $color = static function (string $key) use ($d, $error): ?string {
            $v = $d[$key] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_string($v) || preg_match('/^#[0-9A-Fa-f]{6}$/', $v) !== 1) {
                $error('design.'.$key, __('Usa un color en formato #RRGGBB.'));

                return null;
            }

            return strtoupper($v);
        };
        $pick = static fn (string $key, array $allowed): mixed => in_array($d[$key] ?? null, $allowed, true) ? $d[$key] : $def[$key];
        $optionalOffset = static fn (mixed $v): ?int => $v === null || $v === '' ? null : max(self::OFFSET['min'], min(self::OFFSET['max'], is_numeric($v) ? (int) $v : self::OFFSET['default']));
        $after = static fn (string $mode, mixed $v, int $seconds = self::AFTER_SECONDS['default']): int => $mode === 'scroll'
            ? max(self::AFTER_PERCENT['min'], min(self::AFTER_PERCENT['max'], is_numeric($v) ? (int) $v : self::AFTER_PERCENT['default']))
            : max(self::AFTER_SECONDS['min'], min(self::AFTER_SECONDS['max'], is_numeric($v) ? (int) $v : $seconds));

        $appear = (string) $pick('appear', self::APPEAR);
        $out = [
            'launcher' => $pick('launcher', self::SHAPES),
            'launcher_size' => $int($d['launcher_size'] ?? null, self::SIZE, (int) $def['launcher_size']),
            'launcher_bg' => $color('launcher_bg'),
            'launcher_fg' => $color('launcher_fg'),
            'launcher_shadow' => $pick('launcher_shadow', array_keys(self::SHADOWS)),
            'launcher_animation' => $pick('launcher_animation', self::ANIMATIONS),
            'launcher_animation_delay' => $int($d['launcher_animation_delay'] ?? null, self::ANIMATION_DELAY, self::ANIMATION_DELAY['default']),
            'offset_bottom' => $int($d['offset_bottom'] ?? null, self::OFFSET, self::OFFSET['default']),
            'offset_side' => $int($d['offset_side'] ?? null, self::OFFSET, self::OFFSET['default']),
            'mobile_position' => in_array($d['mobile_position'] ?? null, ['left', 'right'], true) ? $d['mobile_position'] : null,
            'mobile_offset_bottom' => $optionalOffset($d['mobile_offset_bottom'] ?? null),
            'mobile_offset_side' => $optionalOffset($d['mobile_offset_side'] ?? null),
            'appear' => $appear,
            'appear_after' => $after($appear, $d['appear_after'] ?? null),
        ];
        if ($kind !== 'web_chat') {
            return $out;
        }
        $image = $d['launcher_image_url'] ?? null;
        if (is_string($image) && trim($image) !== '' && preg_match('#^https://\S+$#i', trim($image)) !== 1) {
            $error('design.launcher_image_url', __('La imagen del botón debe ser un enlace que empiece por https://.'));
        }
        $open = (string) $pick('auto_open', self::AUTO_OPEN);

        return $out + [
            'launcher_icon' => is_string($d['launcher_icon'] ?? null) && array_key_exists($d['launcher_icon'], self::ICONS) ? $d['launcher_icon'] : 'chat',
            'launcher_image_url' => is_string($image) && preg_match('#^https://\S+$#i', trim($image)) === 1 ? mb_substr(trim($image), 0, 1000) : null,
            'launcher_badge' => (bool) ($d['launcher_badge'] ?? true),
            'panel_width' => $int($d['panel_width'] ?? null, self::WIDTH, self::WIDTH['default']),
            'panel_height' => $int($d['panel_height'] ?? null, self::HEIGHT, self::HEIGHT['default']),
            'panel_radius' => $int($d['panel_radius'] ?? null, self::RADIUS, self::RADIUS['default']),
            'font' => $pick('font', array_keys(self::FONTS)),
            'header' => $pick('header', self::HEADERS),
            'header_color' => $color('header_color'),
            'header_color2' => $color('header_color2'),
            'header_always' => (bool) ($d['header_always'] ?? false),
            'visitor_bubble' => $color('visitor_bubble'),
            'agent_bubble' => $color('agent_bubble'),
            'auto_open' => $open,
            'auto_open_after' => $after($open, $d['auto_open_after'] ?? null, (int) $def['auto_open_after']),
        ];
    }

    /**
     * Lo que publica `widgets.json` además de las llaves de siempre, solo lo que cambia respecto a lo de fábrica (un
     * widget sin cambios publica lo mismo de antes):
     *
     * - `vars`: variables CSS (`--bs` tamaño del botón, `--br` su radio, `--lb`/`--lf` sus colores, `--sh` sombra,
     *   `--obm`/`--osm` separación en el celular y, en el chat, `--pw`/`--ph`/`--pr` la ventana, `--ff` la fuente,
     *   `--hb`/`--hf` la cabecera, `--vb`/`--vf` y `--ab`/`--af` las burbujas).
     * - `animation` `{kind, delay}`, `appear` y `auto_open` `{mode, value}`, `mobile_position`; en el chat `icon` (el
     *   trazo), `launcher_image`, `badge: false` y `header_always: true`, y en el de WhatsApp `launcher` (`icon` o
     *   `rounded`: sin el texto).
     *
     * @param  array<string, mixed>  $design  lo guardado (puede no traer las llaves nuevas)
     * @param  string  $brand  el color de la marca del chat (`design.color`), para la cabecera y el botón
     * @return array<string, mixed>
     */
    public static function publish(string $kind, array $design, string $brand = '#4F46E5'): array
    {
        $chat = $kind === 'web_chat';
        $s = $design + self::defaults($kind);
        $def = self::defaults($kind);
        $vars = [];
        $out = [];

        $size = (int) $s['launcher_size'];
        if ($size !== $def['launcher_size']) {
            $vars['--bs'] = $size.'px';
        }
        if ($s['launcher'] === 'rounded') {
            $vars['--br'] = (int) round($size * 0.3).'px';
        }
        if (! $chat && in_array($s['launcher'], ['icon', 'rounded'], true)) {
            // El de WhatsApp: con texto en el computador (el de siempre) o solo el ícono.
            $out['launcher'] = $s['launcher'];
        }
        $bg = self::hex($s['launcher_bg']);
        $fg = self::hex($s['launcher_fg']);
        if ($chat && $bg !== null) {
            $vars['--lb'] = $bg;
        }
        if ($chat && ($bg !== null || $fg !== null)) {
            $vars['--lf'] = $fg ?? ReadableColor::on($bg ?? $brand, '#FFFFFF');
        }
        $shadow = self::SHADOWS[$s['launcher_shadow']] ?? null;
        if ($shadow !== null) {
            $vars['--sh'] = $shadow;
        }
        foreach (['mobile_offset_bottom' => '--obm', 'mobile_offset_side' => '--osm'] as $key => $var) {
            if (is_numeric($s[$key])) {
                $vars[$var] = (int) $s[$key].'px';
            }
        }
        if (! $chat) {
            // El botón de WhatsApp de antes no tenía separación propia (20 px fijos): ahora la lee de aquí.
            foreach (['offset_bottom' => '--ob', 'offset_side' => '--os'] as $key => $var) {
                if ((int) $s[$key] !== self::OFFSET['default']) {
                    $vars[$var] = (int) $s[$key].'px';
                }
            }
        }
        if (in_array($s['launcher_animation'], ['pulse', 'bounce', 'shake'], true)) {
            $out['animation'] = ['kind' => $s['launcher_animation'], 'delay' => (int) $s['launcher_animation_delay']];
        }
        if (in_array($s['appear'], ['time', 'scroll'], true)) {
            $out['appear'] = ['mode' => $s['appear'], 'value' => (int) $s['appear_after']];
        }
        if (in_array($s['mobile_position'], ['left', 'right'], true)) {
            $out['mobile_position'] = $s['mobile_position'];
        }
        if ($chat) {
            $icon = (string) $s['launcher_icon'];
            if ($icon !== 'chat' && array_key_exists($icon, self::ICONS)) {
                $out['icon'] = self::ICONS[$icon];
            }
            if (is_string($s['launcher_image_url']) && preg_match('#^https://\S+$#i', $s['launcher_image_url']) === 1) {
                $out['launcher_image'] = $s['launcher_image_url'];
            }
            if (! (bool) $s['launcher_badge']) {
                $out['badge'] = false;
            }
            foreach (['panel_width' => ['--pw', self::WIDTH], 'panel_height' => ['--ph', self::HEIGHT], 'panel_radius' => ['--pr', self::RADIUS]] as $key => [$var, $range]) {
                if ((int) $s[$key] !== $range['default']) {
                    $vars[$var] = (int) $s[$key].'px';
                }
            }
            $font = self::FONTS[$s['font']] ?? null;
            if ($font !== null) {
                $vars['--ff'] = $font;
            }
            $vars += self::header($s, $brand);
            foreach (['visitor_bubble' => ['--vb', '--vf', '#FFFFFF'], 'agent_bubble' => ['--ab', '--af', '#111827']] as $key => [$var, $text, $prefer]) {
                $color = self::hex($s[$key]);
                if ($color !== null) {
                    $vars[$var] = $color;
                    $vars[$text] = ReadableColor::on($color, $prefer);
                }
            }
            if ((bool) $s['header_always']) {
                $out['header_always'] = true;
            }
            if (in_array($s['auto_open'], ['time', 'scroll'], true)) {
                $out['auto_open'] = ['mode' => $s['auto_open'], 'value' => (int) $s['auto_open_after']];
            }
        }

        return ($vars !== [] ? ['vars' => $vars] : []) + $out;
    }

    /**
     * El color del botón de WhatsApp con «Otro color» (`wa.color = custom`): el fondo elegido y el ícono elegido o el que
     * se lea sobre él. Null si no hay un color guardado (sigue el verde de WhatsApp).
     *
     * @param  array<string, mixed>  $design
     * @return array{bg: string, fg: string}|null
     */
    public static function customColors(array $design): ?array
    {
        $bg = self::hex($design['launcher_bg'] ?? null);
        if ($bg === null) {
            return null;
        }

        return ['bg' => $bg, 'fg' => self::hex($design['launcher_fg'] ?? null) ?? ReadableColor::on($bg, '#FFFFFF')];
    }

    /**
     * La cabecera del chat: sin cambios no se publica (el degradado de la marca de siempre); con un color, el degradado o
     * el color plano con su texto legible; sin color, la del panel.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, string>
     */
    private static function header(array $s, string $brand): array
    {
        if ($s['header'] === 'plain') {
            return ['--hb' => 'var(--bg)', '--hf' => 'var(--tx)'];
        }
        $one = self::hex($s['header_color']);
        $two = self::hex($s['header_color2']);
        if ($s['header'] === 'solid') {
            $color = $one ?? (self::hex($brand) ?? '#4F46E5');

            return ['--hb' => $color, '--hf' => ReadableColor::on($color, '#FFFFFF')];
        }
        if ($one === null && $two === null) {
            return [];
        }
        $first = $one ?? (self::hex($brand) ?? '#4F46E5');
        $text = ReadableColor::on($first, '#FFFFFF');

        return ['--hb' => 'linear-gradient(150deg,'.$first.','.($two ?? self::shade($first, $text === '#FFFFFF' ? -0.25 : 0.25)).')', '--hf' => $text];
    }

    /** El color hacia el negro (a < 0) o hacia el blanco (a > 0), como `shade()` del chat: el segundo tono del degradado. */
    public static function shade(string $hex, float $a): string
    {
        $n = (int) hexdec(ltrim($hex, '#'));
        $out = '#';
        foreach ([16, 8, 0] as $shift) {
            $v = ($n >> $shift) & 255;
            $out .= str_pad(dechex((int) round($a < 0 ? $v * (1 + $a) : $v + (255 - $v) * $a)), 2, '0', STR_PAD_LEFT);
        }

        return strtoupper($out);
    }

    private static function hex(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v) === 1 ? strtoupper($v) : null;
    }
}
