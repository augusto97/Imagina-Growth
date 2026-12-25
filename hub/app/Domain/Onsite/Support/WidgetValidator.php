<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Flows\Library\LibraryDiscount;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Models\Template;
use App\Support\Phone\Phone;
use App\Support\Text\PendingMarks;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Valida y normaliza lo que manda el constructor (SPA) para un widget. Deja solo
 * las claves conocidas, con tipos fijos, para que widgets.json nunca publique
 * algo inesperado. `forActivation` agrega lo que hace falta para mostrarlo en el
 * sitio (campos de contacto, número de WhatsApp, premios, preguntas).
 */
final class WidgetValidator
{
    /**
     * El enlace de una barra: https o una ruta del sitio, nunca `//otro.com` ni `/\otro.com` (que el navegador abre como
     * otro dominio). 0.67.0 (seguridad, G6); el navegador lo vuelve a revisar (`linkUrl` de tracker/widgets/lib/dom.ts).
     */
    public const LINK = '#^(https://|/(?![/\\\\]))#i';

    /** @var array<string, list<string>> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> atributos del modelo más `quiz` (o null)
     */
    public function validate(OnsiteWidget $widget, array $input): array
    {
        $this->errors = [];
        $kind = $widget->kind;
        $out = [];

        if (array_key_exists('name', $input)) {
            $name = is_string($input['name']) ? trim($input['name']) : '';
            if ($name === '' || mb_strlen($name) > 160) {
                $this->error('name', __('Escribe un nombre de hasta 160 caracteres.'));
            }
            $out['name'] = $name;
        }
        if (array_key_exists('site_id', $input)) {
            $out['site_id'] = $this->site($input['site_id']);
        }
        if (array_key_exists('priority', $input)) {
            $out['priority'] = max(0, min(1000, (int) $input['priority']));
        }
        if (array_key_exists('targeting', $input)) {
            $out['targeting'] = $this->targeting(is_array($input['targeting']) ? $input['targeting'] : []);
            if ($kind === 'web_chat' || in_array($kind, OnsiteWidget::CONVERSION_KINDS, true)) {
                // El chat siempre está: los disparadores no aplican (las páginas, dispositivos y visitantes sí). Los de
                // conversión en la tienda (0.55.0) tampoco: salen cuando su condición se cumple (el botón nativo fuera de
                // la pantalla, algo agregado al carrito…).
                $out['targeting']['trigger'] = ['type' => 'immediate', 'value' => null];
            }
            if (in_array($kind, ['sticky_buy', 'popularity'], true)) {
                // El botón de compra fijo y la popularidad solo tienen sentido en la ficha de un producto.
                $out['targeting']['page_types'] = ['product'];
            }
        }
        if (array_key_exists('variants', $input)) {
            $variants = $this->variants($kind, is_array($input['variants']) ? $input['variants'] : []);
            $out['variants'] = $variants;
            $out['design'] = $variants[0]['design'];
            $out['content'] = $variants[0]['content'];
        }
        if (array_key_exists('consent_config', $input)) {
            $out['consent_config'] = $this->consent($kind, is_array($input['consent_config']) ? $input['consent_config'] : []);
        }
        if (array_key_exists('coupon_config', $input)) {
            $out['coupon_config'] = $kind === 'spin_wheel'
                ? $this->prizes(is_array($input['coupon_config']) ? $input['coupon_config'] : [])
                : $this->gift(is_array($input['coupon_config']) ? $input['coupon_config'] : []);
            if (in_array($kind, OnsiteWidget::CONVERSION_KINDS, true)) {
                // Conversión en la tienda (0.55.0): nunca dan cupón.
                $out['coupon_config']['enabled'] = false;
            }
        }
        if (array_key_exists('quiz', $input) && $kind === 'quiz') {
            $out['quiz'] = $this->quiz(is_array($input['quiz']) ? $input['quiz'] : []);
        }
        foreach (['starts_at', 'ends_at'] as $key) {
            if (array_key_exists($key, $input)) {
                $out[$key] = $this->date($key, $input[$key]);
            }
        }
        $starts = $out['starts_at'] ?? $widget->starts_at;
        $ends = $out['ends_at'] ?? $widget->ends_at;
        if ($starts !== null && $ends !== null && ! $ends->greaterThan($starts)) {
            $this->error('ends_at', __('La fecha de fin debe ser posterior a la de inicio.'));
        }

        $this->throwIfErrors();

        return $out;
    }

    /** Lo mínimo para activar el widget: si falta algo, ValidationException con el motivo. */
    public function assertActivatable(OnsiteWidget $widget, bool $promisesCoupon = true): void
    {
        $this->errors = [];
        // Un cupón que ninguna de sus webs puede crear (0.95.0): se dice antes de publicarlo, no cuando alguien se queda esperando el suyo.
        if ($promisesCoupon && WidgetSites::promisesInVain($widget)) {
            $this->error('coupon_config', $widget->kind === 'spin_wheel'
                ? __('En tu web no podemos crear cupones, y la ruleta los necesita. Usa un popup y escribe el código que crees en tu tienda en su mensaje de gracias.')
                : __('En tu web no podemos crear cupones. Apaga el cupón y, si quieres dar uno, créalo en tu tienda y escribe el código en el mensaje de gracias.'));
        }
        foreach (WidgetSchema::variants($widget) as $variant) {
            $content = $variant['content'];
            $keys = array_column((array) ($content['fields'] ?? []), 'key');
            if (in_array($widget->kind, OnsiteWidget::CONVERSION_KINDS, true)) {
                $this->assertConversion($widget, $content);

                continue;
            }
            if ($widget->kind === 'web_chat') {
                foreach (['title', 'greeting', 'placeholder'] as $key) {
                    if (trim((string) ($content[$key] ?? '')) === '') {
                        $this->error('content.'.$key, __('El chat necesita su título, el saludo y el texto de la caja.'));
                    }
                }

                continue;
            }
            if ($widget->kind === 'wa_widget') {
                if (Phone::toE164('+'.ltrim((string) ($content['wa']['number'] ?? ''), '+'), 'CO') === null) {
                    $this->error('wa.number', __('Escribe el número de WhatsApp con el indicativo del país (por ejemplo, 573001234567).'));
                }

                continue;
            }
            $contactOptional = ($widget->kind === 'quiz' && (bool) ($content['contact_optional'] ?? false))
                || ($widget->kind === 'bar' && $keys === [] && ($content['url'] ?? '') !== '');
            if (! $contactOptional && ! in_array('email', $keys, true) && ! in_array('phone', $keys, true)) {
                $this->error('fields', __('La variante :v debe pedir un correo o un WhatsApp.', ['v' => strtoupper($variant['key'])]));
            }
            if ($widget->kind === 'two_step') {
                $second = array_column((array) ($content['step2']['fields'] ?? []), 'key');
                if ($second === []) {
                    $this->error('step2.fields', __('El segundo paso debe pedir al menos un dato.'));
                }
            }
            if (trim((string) ($content['title'] ?? '')) === '' || trim((string) ($content['cta'] ?? '')) === '') {
                $this->error('content', __('Cada variante necesita un título y el texto del botón.'));
            }
        }
        if ($widget->kind === 'spin_wheel') {
            $prizes = (array) ($widget->coupon_config['prizes'] ?? []);
            if (count($prizes) < 2 || array_sum(array_map(fn ($p) => (int) ($p['weight'] ?? 0), $prizes)) <= 0) {
                $this->error('coupon_config.prizes', __('La ruleta necesita al menos 2 premios y probabilidades que sumen más de 0.'));
            }
        }
        if ($widget->kind === 'quiz' && count((array) ($widget->quiz->questions ?? [])) === 0) {
            $this->error('quiz.questions', __('El quiz necesita al menos una pregunta.'));
        }
        $this->assertComplete($widget);
        $this->throwIfErrors();
    }

    /** Lo que llegó de otro negocio sin su valor (0.94.0): el descuento que promete o un «[teléfono]» que nadie cambió no salen al sitio. */
    private function assertComplete(OnsiteWidget $widget): void
    {
        $coupon = (array) ($widget->coupon_config ?? []);
        $gifts = $widget->kind === 'spin_wheel' ? array_filter(array_map(fn (mixed $p): mixed => is_array($p) ? ($p['coupon'] ?? null) : null, (array) ($coupon['prizes'] ?? [])), 'is_array')
            : (($coupon['enabled'] ?? false) ? [$coupon] : []);
        if (array_filter($gifts, fn (array $gift): bool => LibraryDiscount::isBlank($gift)) !== []) {
            $this->error('coupon_config.amount', __('Escribe cuánto descuenta el cupón.'));
        }
        if (($missing = PendingMarks::message([$widget->content, $widget->variants, $widget->quiz?->questions, $widget->quiz?->outcomes])) !== null) {
            $this->error('content', $missing);
        }
    }

    /**
     * Lo mínimo de los widgets de conversión en la tienda (0.55.0): la barra de envío gratis necesita el monto; la de
     * «sale hoy», al menos un día de despacho y la hora de corte; la cuenta regresiva, la fecha de fin del widget (cuenta
     * hasta el fin real, nunca una que se reinicia). Los demás, su texto.
     *
     * @param  array<string, mixed>  $content
     */
    private function assertConversion(OnsiteWidget $widget, array $content): void
    {
        if ($widget->kind === 'store_bar') {
            $mode = (string) ($content['mode'] ?? 'free_shipping');
            if ($mode === 'free_shipping' && ! (is_numeric($content['amount'] ?? null) && (float) $content['amount'] > 0)) {
                $this->error('content.amount', __('Escribe desde qué valor del carrito el envío es gratis.'));
            }
            if ($mode === 'ships_today' && ((array) ($content['ship_days'] ?? []) === [] || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($content['cutoff'] ?? '')) !== 1)) {
                $this->error('content.cutoff', __('Elige los días de despacho y la hora de corte.'));
            }
            if ($mode === 'countdown' && $widget->ends_at === null) {
                $this->error('ends_at', __('La cuenta regresiva necesita la fecha de fin del widget: cuenta hasta ese momento.'));
            }
            if (trim((string) ($content['text'] ?? '')) === '') {
                $this->error('content.text', __('Escribe el texto de la barra.'));
            }

            return;
        }
        if ($widget->kind === 'popularity' && ! str_contains((string) ($content['text'] ?? ''), '{n}')) {
            $this->error('content.text', __('El texto debe llevar {n}, donde va la cifra.'));
        }
        if ($widget->kind === 'cart_suggest' && trim((string) ($content['title'] ?? '')) === '') {
            $this->error('content.title', __('Escribe el título de los sugeridos.'));
        }
        if (in_array($widget->kind, ['sticky_buy', 'cart_suggest'], true) && trim((string) ($content['cta'] ?? '')) === '') {
            $this->error('content.cta', __('Escribe el texto del botón.'));
        }
    }

    private function site(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $site = is_string($value) ? Site::findByPublicId($value) : null;
        if ($site === null) {
            $this->error('site_id', __('El sitio no existe en este espacio de trabajo.'));
        }

        return $site?->id;
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private function targeting(array $t): array
    {
        $trigger = is_array($t['trigger'] ?? null) ? $t['trigger'] : [];
        $type = in_array($trigger['type'] ?? null, WidgetSchema::TRIGGERS, true) ? (string) $trigger['type'] : 'time';
        $value = match ($type) {
            'time' => max(0, min(600, (int) ($trigger['value'] ?? 8))),
            'scroll' => max(1, min(100, (int) ($trigger['value'] ?? 50))),
            'click' => is_string($trigger['value'] ?? null) && $trigger['value'] !== '' ? mb_substr($trigger['value'], 0, 200) : null,
            default => null,
        };
        $pages = is_array($t['pages'] ?? null) ? $t['pages'] : [];
        $utm = [];
        foreach (['source', 'medium', 'campaign'] as $key) {
            $v = $t['utm'][$key] ?? null;
            if (is_string($v) && trim($v) !== '') {
                $utm[$key] = mb_substr(trim($v), 0, 100);
            }
        }
        $countries = array_values(array_unique(array_filter(array_map(
            fn ($c) => is_string($c) && preg_match('/^[A-Za-z]{2}$/', $c) ? strtoupper($c) : null, (array) ($t['countries'] ?? []),
        ))));
        // Regla por ciudad (0.55.0): sin repetidas aunque cambien las mayúsculas o las tildes; se guarda como se escribió.
        $cities = [];
        foreach ((array) ($t['cities'] ?? []) as $city) {
            $city = is_string($city) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $city)), 0, 80) : '';
            if ($city !== '' && ! array_key_exists(WidgetSchema::city($city), $cities)) {
                $cities[WidgetSchema::city($city)] = $city;
            }
        }
        if (count($cities) > WidgetSchema::MAX_CITIES) {
            $this->error('targeting.cities', __('Elige hasta :n ciudades.', ['n' => WidgetSchema::MAX_CITIES]));
        }
        $segments = [];
        foreach ((array) ($t['segments'] ?? []) as $id) {
            if (is_string($id) && Segment::findByPublicId($id) !== null) {
                $segments[] = $id;
            } else {
                $this->error('targeting.segments', __('Uno de los grupos de clientes no existe.'));
            }
        }
        $cart = $t['cart_value_min'] ?? null;
        $cart = is_numeric($cart) && (float) $cart > 0 ? number_format((float) $cart, 2, '.', '') : null;
        $frequency = is_array($t['frequency'] ?? null) ? $t['frequency'] : [];
        $newVisitors = $t['new_visitors'] ?? null;

        return [
            'trigger' => ['type' => $type, 'value' => $value],
            'pages' => ['include' => $this->patterns($pages['include'] ?? []), 'exclude' => $this->patterns($pages['exclude'] ?? [])],
            'page_types' => array_values(array_intersect(WidgetSchema::PAGE_TYPES, (array) ($t['page_types'] ?? []))),
            'devices' => array_values(array_intersect(WidgetSchema::DEVICES, (array) ($t['devices'] ?? []))),
            'new_visitors' => is_bool($newVisitors) ? $newVisitors : null,
            'utm' => $utm,
            'referral' => (bool) ($t['referral'] ?? false),
            'countries' => $countries,
            'cities' => array_slice(array_values($cities), 0, WidgetSchema::MAX_CITIES),
            'segments' => array_values(array_unique($segments)),
            'cart_value_min' => $cart,
            'hide_for_subscribers' => (bool) ($t['hide_for_subscribers'] ?? true),
            'frequency' => [
                'max_views' => max(0, min(50, (int) ($frequency['max_views'] ?? 2))),
                'cooldown_days' => max(0, min(365, (int) ($frequency['cooldown_days'] ?? 7))),
            ],
        ] + (($hours = $this->hours($t['hours'] ?? null)) !== null ? ['hours' => $hours] : []);
    }

    /**
     * Días y horas en que se muestra (0.59.0, `WidgetHours`): `business` (el horario de atención del negocio) o
     * `custom` con los días ISO (1 = lunes) y la franja `HH:MM`; sin regla, null (siempre).
     *
     * @return array{mode: string, days?: list<int>, from?: string, to?: string}|null
     */
    private function hours(mixed $h): ?array
    {
        if (! is_array($h) || ! in_array($h['mode'] ?? null, WidgetHours::MODES, true)) {
            return null;
        }
        if ($h['mode'] === 'business') {
            return ['mode' => 'business'];
        }
        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($h['days'] ?? [])), fn (int $d) => $d >= 1 && $d <= 7)));
        sort($days);
        $from = is_string($h['from'] ?? null) && WidgetHours::isTime($h['from']) ? $h['from'] : null;
        $to = is_string($h['to'] ?? null) && WidgetHours::isTime($h['to']) ? $h['to'] : null;
        if ($days === []) {
            $this->error('targeting.hours.days', __('Elige al menos un día para mostrarlo.'));
        }
        if ($from === null || $to === null || $from === $to) {
            $this->error('targeting.hours.from', __('Escribe desde y hasta qué hora se muestra (por ejemplo, 08:00 a 18:00).'));
        }

        return ['mode' => 'custom', 'days' => $days, 'from' => $from ?? '00:00', 'to' => $to ?? '23:59'];
    }

    /** @return list<string> */
    private function patterns(mixed $list): array
    {
        $out = [];
        foreach ((array) $list as $p) {
            if (! is_string($p) || trim($p) === '') {
                continue;
            }
            $p = trim($p);
            $path = parse_url($p, PHP_URL_PATH);
            $p = str_starts_with($p, 'http') && is_string($path) ? $path : $p;
            $out[] = mb_substr(str_starts_with($p, '/') ? $p : '/'.$p, 0, 200);
        }

        return array_slice(array_values(array_unique($out)), 0, 50);
    }

    /**
     * @param  array<int|string, mixed>  $variants
     * @return list<array{key: string, weight: int, design: array<string, mixed>, content: array<string, mixed>}>
     */
    private function variants(string $kind, array $variants): array
    {
        $out = [];
        $keys = ['a', 'b', 'c', 'd'];
        foreach (array_values($variants) as $i => $variant) {
            if ($i >= count($keys) || ! is_array($variant)) {
                continue;
            }
            $out[] = [
                'key' => $keys[$i],
                'weight' => max(0, min(100, (int) ($variant['weight'] ?? (int) floor(100 / max(1, count($variants)))))),
                'design' => $this->design($kind, is_array($variant['design'] ?? null) ? $variant['design'] : []),
                'content' => $this->content($kind, is_array($variant['content'] ?? null) ? $variant['content'] : [], $keys[$i]),
            ];
        }
        if ($out === []) {
            $this->error('variants', __('El widget necesita al menos una variante.'));
            $defaults = WidgetSchema::defaults($kind);

            return [['key' => 'a', 'weight' => 100, 'design' => $defaults['design'], 'content' => $defaults['content']]];
        }
        if (array_sum(array_column($out, 'weight')) <= 0) {
            $this->error('variants', __('Los pesos de las variantes deben sumar más de 0.'));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function design(string $kind, array $d): array
    {
        if ($kind === 'web_chat') {
            $color = $d['color'] ?? null;
            $extras = WidgetSchema::webChatExtras()['design'];
            $avatar = $d['avatar_url'] ?? null;
            $offset = fn (mixed $v): int => max(WidgetSchema::WEB_CHAT_OFFSET['min'], min(WidgetSchema::WEB_CHAT_OFFSET['max'], is_numeric($v) ? (int) $v : WidgetSchema::WEB_CHAT_OFFSET['default']));
            if (is_string($avatar) && $avatar !== '' && preg_match('#^https://#i', $avatar) !== 1) {
                $this->error('design.avatar_url', __('La foto del agente debe ser un enlace que empiece por https://.'));
            }

            return [
                'position' => in_array($d['position'] ?? null, WidgetSchema::POSITIONS['web_chat'], true) ? $d['position'] : 'right',
                'color' => is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1 ? strtoupper($color) : '#4F46E5',
                'mode' => in_array($d['mode'] ?? null, WidgetSchema::WEB_CHAT_MODES, true) ? $d['mode'] : $extras['mode'],
                'launcher' => in_array($d['launcher'] ?? null, WidgetSchema::WEB_CHAT_LAUNCHERS, true) ? $d['launcher'] : $extras['launcher'],
                'avatar_url' => is_string($avatar) && preg_match('#^https://#i', $avatar) === 1 ? mb_substr($avatar, 0, 1000) : null,
                'offset_bottom' => $offset($d['offset_bottom'] ?? null),
                'offset_side' => $offset($d['offset_side'] ?? null),
                // 0.59.0 (chat-web.md §8): el botón, la ventana, la fuente, los colores y cuándo aparece o se abre.
            ] + LauncherStyle::clean('web_chat', $d, $this->error(...));
        }
        $positions = WidgetSchema::POSITIONS[$kind] ?? WidgetSchema::POSITIONS['popup'];
        $theme = is_array($d['theme'] ?? null) ? $d['theme'] : [];
        $defaults = ['background' => '#FFFFFF', 'text' => '#111827', 'accent' => '#4F46E5', 'accent_text' => '#FFFFFF'];
        $colors = [];
        foreach ($defaults as $key => $default) {
            $v = $theme[$key] ?? null;
            $colors[$key] = is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v) ? strtoupper($v) : $default;
        }
        if (in_array($kind, OnsiteWidget::CONVERSION_KINDS, true)) {
            // Conversión en la tienda (0.55.0): los colores y, en la barra, si va arriba o abajo.
            return $kind === 'store_bar'
                ? ['position' => in_array($d['position'] ?? null, $positions, true) ? $d['position'] : $positions[0], 'theme' => $colors]
                : ['theme' => $colors];
        }
        $image = self::imageUrl($d['image_url'] ?? null);

        return array_filter([
            'position' => in_array($d['position'] ?? null, $positions, true) ? $d['position'] : $positions[0],
            'layout' => in_array($d['layout'] ?? null, ['image_left', 'image_top', 'text_only'], true) ? $d['layout'] : 'text_only',
            'display' => $kind === 'quiz' ? (($d['display'] ?? 'popup') === 'embedded' ? 'embedded' : 'popup') : null,
            'image_url' => $image,
            // 0.34.0 (W11): el estilo solo en los tipos que lo usan; el clásico no se guarda.
            'style' => in_array($kind, WidgetSchema::STYLE_KINDS, true) && in_array($d['style'] ?? null, WidgetSchema::STYLES, true) && $d['style'] !== 'classic' ? $d['style'] : null,
            // 0.59.0: los ajustes finos, solo los que se cambiaron y en los tipos con estilo.
            'look' => in_array($kind, WidgetSchema::STYLE_KINDS, true) ? self::look(is_array($d['look'] ?? null) ? $d['look'] : []) : null,
            'theme' => $colors,
        ], fn ($v) => $v !== null)
            // El botón de WhatsApp (0.59.0): forma, tamaño, colores, sombra, animación, separación y cuándo aparece.
            + ($kind === 'wa_widget' ? array_filter(LauncherStyle::clean('wa_widget', $d, $this->error(...)), fn ($v) => $v !== null) : []);
    }

    /**
     * Los ajustes finos del diseño (`design.look`, 0.59.0): cada llave con un valor de `WidgetSchema::LOOK`, el radio
     * entre 0 y 32 px y la franja y las mayúsculas como sí o no. Lo que no se entiende se descarta; vacío es null.
     *
     * @param  array<string, mixed>  $look
     * @return array<string, int|string|bool>|null
     */
    public static function look(array $look): ?array
    {
        $out = [];
        $corners = $look['corners'] ?? null;
        if (is_numeric($corners)) {
            $out['corners'] = max(WidgetSchema::LOOK_CORNERS['min'], min(WidgetSchema::LOOK_CORNERS['max'], (int) $corners));
        }
        foreach (WidgetSchema::LOOK as $key => $values) {
            if (in_array($look[$key] ?? null, $values, true)) {
                $out[$key] = $look[$key];
            }
        }
        foreach (['stripe', 'caps'] as $key) {
            if (is_bool($look[$key] ?? null)) {
                $out[$key] = $look[$key];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function content(string $kind, array $c, string $variant): array
    {
        if ($kind === 'web_chat') {
            return $this->chatContent($c);
        }
        if (in_array($kind, OnsiteWidget::CONVERSION_KINDS, true)) {
            return $this->conversionContent($kind, $c);
        }
        $out = [
            'title' => $this->text($c['title'] ?? '', 200),
            'body' => $this->text($c['body'] ?? '', 600),
            'fields' => $this->fields($c['fields'] ?? [], "variants.{$variant}.fields"),
            'cta' => $this->text($c['cta'] ?? '', 60),
            'success' => $this->text($c['success'] ?? '', 300),
            'footer' => $this->text($c['footer'] ?? '', 300),
        ];
        if ($kind === 'two_step') {
            $s = is_array($c['step2'] ?? null) ? $c['step2'] : [];
            $out['step2'] = [
                'title' => $this->text($s['title'] ?? '', 200),
                'body' => $this->text($s['body'] ?? '', 600),
                'fields' => $this->fields($s['fields'] ?? [], "variants.{$variant}.step2.fields"),
                'cta' => $this->text($s['cta'] ?? '', 60),
                'success' => $this->text($s['success'] ?? '', 300),
                'skip' => $this->text($s['skip'] ?? '', 60),
            ];
        }
        if ($kind === 'spin_wheel') {
            $out['lose'] = $this->text($c['lose'] ?? '', 300);
        }
        if ($kind === 'bar') {
            // Barra sin campos: el botón lleva a este enlace (https o una ruta del sitio).
            $out['url'] = self::ctaUrl($c['url'] ?? null);
        }
        if ($kind === 'teaser') {
            $out['teaser'] = $this->text($c['teaser'] ?? '', 60);
        }
        if ($kind === 'quiz') {
            $out['start'] = $this->text($c['start'] ?? '', 60);
            $out['contact_optional'] = (bool) ($c['contact_optional'] ?? false);
        }
        // Popup al nivel de Privy (0.30.0, W4 y W3): «No, gracias» (vacío a propósito: sin el enlace; sin la llave, el
        // de fábrica) y «Recíbelo por WhatsApp» (sin la llave, apagado: un widget de antes no cambia solo).
        if (in_array($kind, WidgetSchema::DECLINE_KINDS, true)) {
            $out['decline'] = array_key_exists('decline', $c) ? $this->text($c['decline'], 60) : __('No, gracias');
        }
        if (in_array($kind, WidgetSchema::CLAIM_KINDS, true)) {
            $claim = is_array($c['whatsapp_claim'] ?? null) ? $c['whatsapp_claim'] : [];
            $defaults = WidgetSchema::claimDefaults($kind);
            $out['whatsapp_claim'] = [
                'enabled' => (bool) ($claim['enabled'] ?? false),
                'label' => $this->text($claim['label'] ?? '', 40) ?: $defaults['label'],
                'text' => $this->text($claim['text'] ?? '', 200) ?: $defaults['text'],
            ];
        }
        if ($kind === 'wa_widget') {
            $wa = is_array($c['wa'] ?? null) ? $c['wa'] : [];
            $number = preg_replace('/\D+/', '', (string) ($wa['number'] ?? '')) ?? '';
            // Botón con contexto (0.30.0, W9): color, saludo según el horario y el texto en la ficha de un producto. Lo que
            // falta en uno guardado antes queda apagado; un texto vacío vuelve al de fábrica.
            $extras = WidgetSchema::waExtras();
            $out['wa'] = ['number' => mb_substr($number, 0, 20), 'text' => $this->text($wa['text'] ?? '', 300),
                'color' => in_array($wa['color'] ?? '', ['brand', 'custom'], true) ? $wa['color'] : 'whatsapp',
                'greeting' => (bool) ($wa['greeting'] ?? false),
                'open_text' => $this->text($wa['open_text'] ?? '', 80) ?: $extras['open_text'],
                'closed_text' => $this->text($wa['closed_text'] ?? '', 80) ?: $extras['closed_text'],
                'product' => (bool) ($wa['product'] ?? false),
                'product_text' => $this->text($wa['product_text'] ?? '', 300) ?: $extras['product_text'],
                'call' => (bool) ($wa['call'] ?? false)];
            $out['fields'] = [];
        }

        return $out;
    }

    /**
     * Textos del chat de la web (docs/diseno/chat-web.md §3.5) y la apertura cuando el comprador duda.
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function chatContent(array $c): array
    {
        $out = [];
        foreach (WidgetSchema::WEB_CHAT_TEXTS as $key => $max) {
            $out[$key] = $this->text($c[$key] ?? '', $max);
        }
        $p = is_array($c['proactive'] ?? null) ? $c['proactive'] : [];
        $out['whatsapp'] = (bool) ($c['whatsapp'] ?? false);
        // «Llamar por WhatsApp» en el menú del chat (0.36.0): solo con WhatsApp en el chat.
        $out['whatsapp_call'] = $out['whatsapp'] && (bool) ($c['whatsapp_call'] ?? false);
        // 0.26.0 (chat-web.md §7): preguntas sugeridas, cuándo ofrecer dejar el contacto, calificación y sonido.
        $suggestions = [];
        foreach ((array) ($c['suggestions'] ?? []) as $q) {
            $q = is_string($q) ? $this->text($q, WidgetSchema::WEB_CHAT_SUGGESTION_LENGTH) : '';
            if ($q !== '' && ! in_array(mb_strtolower($q), array_map('mb_strtolower', $suggestions), true)) {
                $suggestions[] = $q;
            }
        }
        $out['suggestions'] = array_slice($suggestions, 0, WidgetSchema::WEB_CHAT_SUGGESTIONS);
        $out['contact'] = in_array($c['contact'] ?? null, WidgetSchema::WEB_CHAT_CONTACT, true) ? $c['contact'] : 'handoff';
        $out['rating'] = (bool) ($c['rating'] ?? true);
        $out['sound'] = (bool) ($c['sound'] ?? true);
        // 0.90.0 (chat-web.md §10): antes de dar datos de una persona, el chat le pide un código.
        $out['verify'] = (bool) ($c['verify'] ?? false);
        // Las acciones propias que también esperan ese código, además de las que lo esperan siempre (`PersonalActions`).
        $out['verify_actions'] = array_slice(array_values(array_unique(array_filter((array) ($c['verify_actions'] ?? []), fn ($k): bool => is_string($k) && preg_match(AgentAction::KEY, $k) === 1))), 0, 50);
        // 0.59.0 (chat-web.md §8): el estado según el horario del negocio y los textos que se pueden cambiar (vacío: el
        // de fábrica, que no se guarda).
        $out['status_hours'] = (bool) ($c['status_hours'] ?? false);
        foreach (WidgetSchema::WEB_CHAT_MORE_TEXTS as $key => $max) {
            if (($text = $this->text($c[$key] ?? '', $max)) !== '') {
                $out[$key] = $text;
            }
        }
        $out['proactive'] = [
            'enabled' => (bool) ($p['enabled'] ?? false),
            'delay' => max(5, min(600, (int) ($p['delay'] ?? 30))),
            // Nunca en el checkout (PublicWidgetConfig::matchesPage ya no muestra widgets allí).
            'page_types' => array_values(array_intersect(WidgetSchema::PAGE_TYPES, (array) ($p['page_types'] ?? ['product', 'cart']))),
            'text' => $this->text($p['text'] ?? '', 120),
        ];

        return $out;
    }

    /**
     * Textos y opciones de los widgets de conversión en la tienda (0.55.0, modulos.md M12). No llevan campos: solo lo que
     * el paquete `igr-w-store.js` necesita para pintarse. Un texto vacío vuelve al de fábrica.
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function conversionContent(string $kind, array $c): array
    {
        $defaults = WidgetSchema::defaults($kind)['content'];
        if ($kind === 'store_bar') {
            $mode = in_array($c['mode'] ?? null, WidgetSchema::STORE_BAR_MODES, true) ? (string) $c['mode'] : 'free_shipping';
            $texts = WidgetSchema::storeBarTexts($mode);
            $amount = $c['amount'] ?? null;
            $cutoff = is_string($c['cutoff'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $c['cutoff']) === 1 ? $c['cutoff'] : '14:00';
            $days = array_values(array_unique(array_filter(array_map(fn ($d) => is_numeric($d) ? (int) $d : 0, (array) ($c['ship_days'] ?? [])), fn (int $d) => $d >= 1 && $d <= 7)));
            sort($days);
            $url = is_string($c['url'] ?? null) ? trim($c['url']) : '';

            return [
                'mode' => $mode,
                'text' => $this->text($c['text'] ?? '', 160) ?: $texts['text'],
                // La cuenta regresiva no tiene texto de «listo»: al llegar a cero, la barra se quita.
                'done_text' => $mode === 'countdown' ? '' : ($this->text($c['done_text'] ?? '', 160) ?: $texts['done_text']),
                'amount' => $mode === 'free_shipping' && is_numeric($amount) && (float) $amount > 0 ? number_format((float) $amount, 2, '.', '') : null,
                'cutoff' => $cutoff,
                'ship_days' => array_key_exists('ship_days', $c) ? $days : (array) $defaults['ship_days'],
                'cta' => $this->text($c['cta'] ?? '', 40),
                'url' => self::ctaUrl($url),
            ];
        }
        if ($kind === 'sticky_buy') {
            return [
                'cta' => $this->text($c['cta'] ?? '', 40) ?: (string) $defaults['cta'],
                'show_price' => (bool) ($c['show_price'] ?? true),
            ];
        }
        if ($kind === 'cart_suggest') {
            return [
                'title' => $this->text($c['title'] ?? '', 80) ?: (string) $defaults['title'],
                'cta' => $this->text($c['cta'] ?? '', 30) ?: (string) $defaults['cta'],
                'limit' => max(1, min(4, is_numeric($c['limit'] ?? null) ? (int) $c['limit'] : 3)),
            ];
        }
        $metric = in_array($c['metric'] ?? null, WidgetSchema::POPULARITY_METRICS, true) ? (string) $c['metric'] : 'sold_30d';

        return [
            'metric' => $metric,
            'min' => max(WidgetSchema::POPULARITY_FLOOR, min(1000, is_numeric($c['min'] ?? null) ? (int) $c['min'] : 5)),
            'text' => $this->text($c['text'] ?? '', 120) ?: WidgetSchema::popularityTexts()[$metric],
        ];
    }

    /** @return list<array{key: string, type: string, required: bool, label: string}> */
    private function fields(mixed $fields, string $path): array
    {
        $out = [];
        foreach ((array) $fields as $field) {
            $key = is_array($field) ? ($field['key'] ?? null) : null;
            if (! is_string($key) || ! isset(WidgetSchema::FIELD_KEYS[$key])) {
                $this->error($path, __('Campo no permitido. Usa correo, WhatsApp, nombre o apellido.'));

                continue;
            }
            if (in_array($key, array_column($out, 'key'), true)) {
                continue;
            }
            $out[] = [
                'key' => $key,
                'type' => WidgetSchema::FIELD_KEYS[$key],
                'required' => (bool) ($field['required'] ?? false),
                'label' => $this->text($field['label'] ?? '', 80),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array{channels: list<string>, double_opt_in: bool, template_id: string|null}
     */
    private function consent(string $kind, array $c): array
    {
        // El botón de WhatsApp no captura; el chat de la web muestra las casillas vigentes al dejar el contacto (`chat.consent`).
        $channels = in_array($kind, ['wa_widget', 'web_chat', ...OnsiteWidget::CONVERSION_KINDS], true) ? [] : array_values(array_intersect(WidgetSchema::CONSENT_CHANNELS, (array) ($c['channels'] ?? [])));
        $template = $c['template_id'] ?? null;
        if (is_string($template) && $template !== '') {
            $model = Template::findByPublicId($template);
            if ($model === null || $model->getAttribute('channel') !== 'email') {
                $this->error('consent_config.template_id', __('La plantilla de confirmación debe ser de correo.'));
                $template = null;
            }
        } else {
            $template = null;
        }

        return ['channels' => $channels, 'double_opt_in' => in_array('email', $channels, true) && (bool) ($c['double_opt_in'] ?? false), 'template_id' => $template];
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function gift(array $c): array
    {
        $enabled = (bool) ($c['enabled'] ?? false);

        // Apagado no se valida el monto: queda como borrador para cuando se encienda.
        return ['enabled' => $enabled, 'first_purchase_only' => (bool) ($c['first_purchase_only'] ?? false)] + $this->coupon($c, 'coupon_config', $enabled);
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array{kind: string, amount: string, expires_in_days: int, prefix: string, minimum_amount: string|null}
     */
    private function coupon(array $c, string $path, bool $strict = true): array
    {
        $kind = in_array($c['kind'] ?? null, WidgetSchema::COUPON_KINDS, true) ? (string) $c['kind'] : 'percent';
        $amount = is_numeric($c['amount'] ?? null) ? (float) $c['amount'] : 0.0;
        if (! $strict) {
            $amount = $kind === 'percent' ? max(0.0, min(100.0, $amount)) : max(0.0, $amount);
        } elseif ($kind === 'percent' && ($amount <= 0 || $amount > 100)) {
            $this->error($path.'.amount', __('El porcentaje debe estar entre 1 y 100.'));
        } elseif ($kind === 'fixed_cart' && $amount <= 0) {
            $this->error($path.'.amount', __('Escribe el valor del descuento.'));
        }
        $min = $c['minimum_amount'] ?? null;
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($c['prefix'] ?? '')) ?? '');

        return [
            'kind' => $kind,
            'amount' => number_format($kind === 'free_shipping' ? 0 : $amount, 2, '.', ''),
            'expires_in_days' => max(1, min(365, (int) ($c['expires_in_days'] ?? 7))),
            'prefix' => mb_substr($prefix !== '' ? $prefix : 'IGR', 0, 12),
            'minimum_amount' => is_numeric($min) && (float) $min > 0 ? number_format((float) $min, 2, '.', '') : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array{prizes: list<array<string, mixed>>}
     */
    private function prizes(array $c): array
    {
        $out = [];
        foreach (array_values((array) ($c['prizes'] ?? [])) as $i => $prize) {
            if (! is_array($prize) || $i >= 12) {
                continue;
            }
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($prize['key'] ?? ''))) ?: 'p'.($i + 1);
            if (in_array($key, array_column($out, 'key'), true)) {
                $key .= '_'.($i + 1);
            }
            $label = $this->text($prize['label'] ?? '', 40);
            if ($label === '') {
                $this->error("coupon_config.prizes.{$i}.label", __('Cada premio necesita un nombre.'));
            }
            $out[] = [
                'key' => mb_substr($key, 0, 40),
                'label' => $label,
                'weight' => max(0, min(1000, (int) ($prize['weight'] ?? 0))),
                'coupon' => is_array($prize['coupon'] ?? null) ? $this->coupon($prize['coupon'], "coupon_config.prizes.{$i}") : null,
            ];
        }

        return ['prizes' => $out];
    }

    /**
     * El enlace del botón: https con un host o una ruta del sitio; si no, vacío (0.67.0, seguridad E9). `//host` y `/\host`
     * (que el navegador lee como `//host`) no son rutas del sitio, y nada con barras invertidas ni caracteres de control.
     */
    public static function ctaUrl(mixed $url): string
    {
        $url = is_string($url) ? trim($url) : '';

        return preg_match('#^(?:https://[^/\\\\\s]|/(?![/\\\\]))[^\\\\\x00-\x1f\x7f]*$#i', $url) === 1 ? mb_substr($url, 0, 500) : '';
    }

    /** Una imagen https, o una subida al hub (0.34.0, W11, `WidgetImages`), que vale aunque el hub de pruebas no tenga https. */
    private static function imageUrl(mixed $url): ?string
    {
        return is_string($url) && strlen($url) <= 1000 && (preg_match('#^https://#i', $url) === 1 || WidgetImages::isOwnUrl($url)) ? $url : null;
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array{questions: list<array<string, mixed>>, outcomes: array<string, mixed>}
     */
    private function quiz(array $q): array
    {
        $questions = [];
        $ids = [];
        foreach (array_values((array) ($q['questions'] ?? [])) as $i => $question) {
            if (! is_array($question) || $i >= 20) {
                continue;
            }
            $id = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($question['id'] ?? ''))) ?: 'q'.($i + 1);
            $ids[] = $id;
            $options = [];
            foreach (array_values((array) ($question['options'] ?? [])) as $j => $option) {
                if (! is_array($option) || $j >= 12) {
                    continue;
                }
                $attributes = [];
                foreach ((array) ($option['attributes'] ?? []) as $k => $v) {
                    if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k) && (is_scalar($v))) {
                        $attributes[$k] = mb_substr((string) $v, 0, 100);
                    }
                }
                $options[] = array_filter([
                    'key' => preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($option['key'] ?? ''))) ?: 'o'.($j + 1),
                    'label' => $this->text($option['label'] ?? '', 120),
                    'next' => is_string($option['next'] ?? null) && $option['next'] !== '' ? $option['next'] : null,
                    'attributes' => $attributes !== [] ? $attributes : null,
                    // La foto de la opción (0.34.0, W12): https o una subida al hub, como la imagen del diseño.
                    'image' => self::imageUrl($option['image'] ?? null),
                ], fn ($v) => $v !== null);
            }
            if (count($options) < 2) {
                $this->error("quiz.questions.{$i}", __('Cada pregunta necesita al menos 2 opciones.'));
            }
            $attribute = $question['attribute'] ?? null;
            $questions[] = array_filter([
                'id' => $id,
                'text' => $this->text($question['text'] ?? '', 200),
                'attribute' => is_string($attribute) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $attribute) ? $attribute : null,
                'options' => $options,
            ], fn ($v) => $v !== null);
        }
        // La lógica solo puede saltar a preguntas que existen (o terminar).
        foreach ($questions as $i => $question) {
            foreach ($question['options'] as $option) {
                $next = $option['next'] ?? null;
                if ($next !== null && $next !== 'end' && ! in_array($next, $ids, true)) {
                    $this->error("quiz.questions.{$i}", __('Una opción salta a una pregunta que no existe.'));
                }
            }
        }

        $outcomes = is_array($q['outcomes'] ?? null) ? $q['outcomes'] : [];
        $rules = [];
        foreach (array_values((array) ($outcomes['rules'] ?? [])) as $i => $rule) {
            if (! is_array($rule) || $i >= 30) {
                continue;
            }
            $match = [];
            foreach ((array) ($rule['match'] ?? []) as $qid => $keys) {
                if (in_array($qid, $ids, true)) {
                    $match[(string) $qid] = array_values(array_filter((array) $keys, 'is_string'));
                }
            }
            $rules[] = [
                'id' => 'r'.($i + 1),
                'label' => $this->text($rule['label'] ?? '', 120),
                'match' => $match,
                'products' => $this->productRule(is_array($rule['products'] ?? null) ? $rule['products'] : []),
                'message' => $this->text($rule['message'] ?? '', 300),
            ];
        }
        $fallback = is_array($outcomes['fallback'] ?? null) ? $outcomes['fallback'] : [];

        return [
            'questions' => $questions,
            'outcomes' => [
                'rules' => $rules,
                'fallback' => ['products' => $this->productRule(is_array($fallback['products'] ?? null) ? $fallback['products'] : ['kind' => 'trending']), 'message' => $this->text($fallback['message'] ?? '', 300)],
                'limit' => max(1, min(12, (int) ($outcomes['limit'] ?? 4))),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function productRule(array $p): array
    {
        $ids = fn (mixed $list) => array_values(array_slice(array_filter(array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 64) : null, (array) $list)), 0, 50));
        $kind = $p['kind'] ?? null;

        return [
            'product_ids' => $ids($p['product_ids'] ?? []),
            'category_ids' => $ids($p['category_ids'] ?? []),
            'brands' => array_values(array_slice(array_filter(array_map(fn ($v) => is_string($v) ? mb_substr(trim($v), 0, 120) : null, (array) ($p['brands'] ?? []))), 0, 20)),
            'max_price' => is_numeric($p['max_price'] ?? null) && (float) $p['max_price'] > 0 ? number_format((float) $p['max_price'], 2, '.', '') : null,
            'kind' => in_array($kind, ['trending', 'best_sellers_category', 'para_ti'], true) ? $kind : null,
        ];
    }

    private function date(string $key, mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value)->utc();
        } catch (\Throwable) {
            $this->error($key, __('La fecha no es válida.'));

            return null;
        }
    }

    private function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim(strip_tags($value)), 0, $max) : '';
    }

    private function error(string $key, string $message): void
    {
        $this->errors[$key][] = $message;
    }

    private function throwIfErrors(): void
    {
        if ($this->errors !== []) {
            $errors = array_map(fn (array $m) => array_values(array_unique($m)), $this->errors);
            $this->errors = [];

            throw ValidationException::withMessages($errors);
        }
    }
}
