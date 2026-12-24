<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Lo que publica `widgets.json` de cada widget (api-connector.md §8.3): el mismo para
 * todos los visitantes, sin probabilidades de la ruleta, sin reglas del quiz ni la
 * configuración del cupón. Las casillas de consentimiento llevan el texto legal
 * vigente y su versión (cumplimiento.md §3.1).
 */
final class PublicWidgetConfig
{
    public function __construct(private readonly ConsentTexts $texts) {}

    /**
     * Widgets activos del sitio para ese tipo de página y ruta, por prioridad.
     *
     * @return Collection<int, OnsiteWidget>
     */
    public function live(Site $site, ?string $pageType = null, ?string $path = null): Collection
    {
        $now = now();

        $widgets = OnsiteWidget::query()->with('quiz')
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $site->id))
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderBy('priority')->orderBy('created_at')->limit(50)->get()
            ->filter(fn (OnsiteWidget $w) => self::matchesPage($w, $pageType, $path));

        // Días y horas (0.59.0): se decide aquí, así vale con cualquier plugin; solo se lee el negocio si alguno lo usa.
        if ($widgets->contains(fn (OnsiteWidget $w) => is_array($w->targeting['hours'] ?? null))) {
            $workspace = Workspace::query()->find($site->workspace_id);
            if ($workspace !== null) {
                $widgets = $widgets->filter(fn (OnsiteWidget $w) => WidgetHours::allows($w, $workspace, $now));
            }
        }

        // Chat de la web (0.21.0, docs/diseno/chat-web.md §3.5): su paquete llega con el plugin 0.1.6; con uno anterior
        // no se publica. Con WhatsApp dentro del chat, el botón de WhatsApp aparte no sale (una sola burbuja).
        if (PluginRelease::older($site->getAttribute('plugin_version'), PluginRelease::WEB_CHAT_MIN)) {
            $widgets = $widgets->reject(fn (OnsiteWidget $w) => $w->kind === 'web_chat');
        }
        // Conversión en la tienda (0.55.0): su paquete (`igr-w-store.js`) llega con el plugin 0.1.18.
        if (PluginRelease::older($site->getAttribute('plugin_version'), PluginRelease::CONVERSION_WIDGETS)) {
            $widgets = $widgets->reject(fn (OnsiteWidget $w) => in_array($w->kind, OnsiteWidget::CONVERSION_KINDS, true));
        }
        $chat = $widgets->first(fn (OnsiteWidget $w) => $w->kind === 'web_chat');
        if ($chat !== null && $widgets->contains('kind', 'wa_widget') && $this->chatWhatsApp($chat) !== null) {
            $widgets = $widgets->reject(fn (OnsiteWidget $w) => $w->kind === 'wa_widget');
        }

        return $widgets->values();
    }

    /** El checkout nunca muestra widgets; los tipos de página y las rutas se filtran aquí y otra vez en el navegador. */
    public static function matchesPage(OnsiteWidget $widget, ?string $pageType, ?string $path): bool
    {
        if ($pageType === 'checkout') {
            return false;
        }
        $t = $widget->targeting ?? [];
        $types = (array) ($t['page_types'] ?? []);
        if ($pageType !== null && $pageType !== '' && $types !== [] && ! in_array($pageType, $types, true)) {
            return false;
        }
        if ($path === null || $path === '') {
            return true;
        }
        foreach ((array) ($t['pages']['exclude'] ?? []) as $pattern) {
            if (is_string($pattern) && self::pathMatches($pattern, $path)) {
                return false;
            }
        }
        $include = (array) ($t['pages']['include'] ?? []);
        if ($include === []) {
            return true;
        }
        foreach ($include as $pattern) {
            if (is_string($pattern) && self::pathMatches($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /** `/tienda/*` cubre `/tienda/` y todo lo de abajo; sin `*`, la ruta exacta (con o sin `/` final). */
    public static function pathMatches(string $pattern, string $path): bool
    {
        $path = '/'.ltrim((string) (parse_url($path, PHP_URL_PATH) ?? $path), '/');
        $regex = '#^'.str_replace('\*', '.*', preg_quote(rtrim($pattern, '/'), '#')).'/?$#i';

        return preg_match($regex, $path) === 1 || ($pattern === '/' && $path === '/');
    }

    /**
     * @return array<string, mixed>
     */
    public function entry(Workspace $workspace, OnsiteWidget $widget): array
    {
        $consents = $this->consents($workspace, $widget);
        $claim = self::claimNumber($workspace, $widget);
        $variants = array_map(fn (array $v) => [
            'key' => $v['key'],
            'weight' => $v['weight'],
            'design' => self::design($widget, $v['design']),
            'content' => $this->content($widget, $v['content'], $consents, $claim),
        ], WidgetSchema::variants($widget));
        $targeting = $widget->targeting ?? WidgetSchema::defaults($widget->kind)['targeting'];
        $targeting['utm'] = (object) ($targeting['utm'] ?? []);
        $targeting['segments'] = array_values((array) ($targeting['segments'] ?? []));
        // Los días y horas se aplican en el hub (`live`): el navegador no los necesita.
        unset($targeting['hours']);
        // Cupón solo para la primera compra (0.78.0): el navegador no se lo ofrece a quien ya compró (`visitor.json`).
        if (self::hidesFromBuyers($widget)) {
            $targeting['no_buyers'] = true;
        }

        $entry = [
            'id' => $widget->publicId(),
            'kind' => $widget->kind,
            'slot' => $widget->slot(),
            'priority' => $widget->priority,
            'variants' => $variants,
            'targeting' => $targeting,
            'design' => $variants[0]['design'],
            'content' => $variants[0]['content'],
            'gives_coupon' => WidgetSchema::givesCoupon($widget),
        ];
        if ($widget->kind === 'quiz') {
            $entry['quiz'] = ['questions' => array_map(fn (array $q) => [
                'id' => (string) $q['id'],
                'text' => (string) ($q['text'] ?? ''),
                'options' => array_map(fn (array $o) => array_filter([
                    'key' => (string) $o['key'], 'label' => (string) ($o['label'] ?? ''), 'next' => $o['next'] ?? null,
                    // La foto de la opción (0.34.0, W12); un plugin anterior a la 0.1.12 la ignora.
                    'image' => isset($o['image']) && is_string($o['image']) ? $o['image'] : null,
                ], fn ($v) => $v !== null), (array) ($q['options'] ?? [])),
            ], (array) ($widget->quiz->questions ?? []))];
        }
        if ($widget->kind === 'web_chat') {
            $entry['chat'] = $this->chat($workspace, $widget);
        }
        if ($widget->kind === 'store_bar') {
            $entry['store'] = self::store($workspace, $widget);
        }
        if ($widget->kind === 'wa_widget') {
            $wa = (array) (WidgetSchema::variants($widget)[0]['content']['wa'] ?? []);
            $entry['wa'] = ['number' => (string) ($wa['number'] ?? ''), 'text' => (string) ($wa['text'] ?? ''), 'position' => (string) ($variants[0]['design']['position'] ?? 'right')]
                + self::waContext($workspace, $wa, (array) (WidgetSchema::variants($widget)[0]['design'] ?? [])) + ['call' => self::waCall($workspace, $wa)];
        }

        return $entry;
    }

    /** ¿El widget regala un cupón que es solo para quien no ha comprado? */
    public static function hidesFromBuyers(OnsiteWidget $widget): bool
    {
        return (bool) ($widget->coupon_config['enabled'] ?? false) && (bool) ($widget->coupon_config['first_purchase_only'] ?? false);
    }

    /**
     * «Llamar por WhatsApp» del botón flotante (0.36.0, plugin 0.1.13): con la opción encendida y el número del botón
     * con las llamadas activas (`CallingAccount::callLink`), el enlace y su texto; si no, null y el botón sale como antes.
     *
     * @param  array<string, mixed>  $wa
     * @return array{url: string, label: string}|null
     */
    public static function waCall(Workspace $workspace, array $wa): ?array
    {
        $link = (bool) ($wa['call'] ?? false) ? CallingAccount::callLink($workspace, (string) ($wa['number'] ?? '')) : null;

        return $link !== null ? ['url' => $link, 'label' => __('Llamar por WhatsApp')] : null;
    }

    /**
     * El botón de WhatsApp con contexto (0.30.0, W9; api-connector.md §8.3), lo que lee `igr-w-wa.js` del plugin 0.1.10:
     *
     * - `bg` y `fg`: el verde de WhatsApp (`BrandKit::WHATSAPP_GREEN`) o el color de la marca, con el texto legible
     *   (`ReadableColor`); así el navegador no calcula contrastes.
     * - `hours`: con el saludo encendido, el horario de atención (Tu negocio; sin guardar, el de fábrica) para que el
     *   navegador decida en la hora del negocio: `tz`, `days` (1 = lunes … 7 = domingo), `start` y `end` en minutos,
     *   `off` (los festivos del país de los próximos 60 días), `open` y `closed` (tres textos: hoy, mañana y otro día,
     *   este con `{d}` para el nombre del día). `widgets.json` es el mismo para todos y se guarda en caché: por eso no
     *   dice si está abierto ahora.
     * - `product`: con el texto de la ficha encendido, el texto con `{producto}` y `{url}`, que el navegador llena con el
     *   producto de `igrPage`.
     *
     * Desde la 0.59.0, con «Otro color» (`color = custom`), el fondo y el ícono que se eligieron en el diseño
     * (`LauncherStyle::customColors`); como los calcula el hub, también los pinta un plugin anterior.
     *
     * @param  array<string, mixed>  $wa
     * @param  array<string, mixed>  $design  el diseño del botón (para «Otro color»)
     * @return array{bg: string, fg: string, hours: array<string, mixed>|null, product: string|null}
     */
    public static function waContext(Workspace $workspace, array $wa, array $design = []): array
    {
        $extras = WidgetSchema::waExtras();
        $custom = ($wa['color'] ?? '') === 'custom' ? LauncherStyle::customColors($design) : null;
        $bg = $custom['bg'] ?? (($wa['color'] ?? '') === 'brand' ? BrandKit::colorOrFallback($workspace) : BrandKit::WHATSAPP_GREEN);
        $text = fn (string $key): string => trim((string) ($wa[$key] ?? '')) !== '' ? trim((string) $wa[$key]) : (string) $extras[$key];

        return [
            'bg' => $bg,
            'fg' => $custom['fg'] ?? ReadableColor::on($bg, '#FFFFFF'),
            'hours' => (bool) ($wa['greeting'] ?? false) ? self::waHours($workspace, $text('open_text'), $text('closed_text')) : null,
            'product' => (bool) ($wa['product'] ?? false) ? $text('product_text') : null,
        ];
    }

    /**
     * El saludo según el horario, como lo lee el botón de WhatsApp del plugin: una franja (`start`/`end` en minutos, la
     * apertura más temprana y el cierre más tarde de la semana) para los días que abre, y los festivos en `off` si el
     * negocio cierra en festivos. Desde la 0.34.0 (A11) va también `week`, la franja de cada día (1 = lunes … 7 = domingo,
     * null = cerrado), para el plugin que la lea; el de hoy ignora la llave.
     *
     * @return array{tz: string, days: list<int>, start: int, end: int, week: list<array{0: int, 1: int}|null>, off: list<string>, open: string, closed: list<string>}|null
     */
    private static function waHours(Workspace $workspace, string $open, string $closed): ?array
    {
        $hours = BusinessHours::orDefault($workspace);
        $minutes = fn (string $hhmm): int => (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
        $span = BusinessHours::span($hours);
        if ($span === null) {
            return null;
        }
        [$start, $end] = [$minutes($span['start']), $minutes($span['end'])];
        $week = [];
        foreach (array_keys(BusinessHours::DAYS) as $iso) {
            $range = BusinessHours::on($hours, $iso);
            $week[] = $range === null ? null : [$minutes($range['start']), $minutes($range['end'])];
        }
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $last = $today->addDays(60);
        $off = [];
        foreach (BusinessHours::closedOnHolidays($hours) ? array_unique([$today->year, $last->year]) : [] as $year) {
            foreach (array_keys(Holidays::forYear((string) ($workspace->country ?: 'CO'), $year)) as $date) {
                if ($date >= $today->format('Y-m-d') && $date <= $last->format('Y-m-d')) {
                    $off[] = (string) $date;
                }
            }
        }
        $at = intdiv($start, 60).':'.str_pad((string) ($start % 60), 2, '0', STR_PAD_LEFT);
        $when = [__('hoy a las :hora', ['hora' => $at]), __('mañana a las :hora', ['hora' => $at]), __('el {d} a las :hora', ['hora' => $at])];

        return [
            'tz' => $tz, 'days' => BusinessHours::openDays($hours), 'start' => $start, 'end' => $end, 'week' => $week, 'off' => $off,
            'open' => $open, 'closed' => array_map(fn (string $w): string => str_replace('{cuando}', $w, $closed), $when),
        ];
    }

    /**
     * Lo que la barra de la tienda (0.55.0) necesita para contar en el navegador: la zona horaria del negocio, los
     * festivos de su país en los próximos 60 días (ese día no se despacha) y el fin real del widget en UTC (la cuenta
     * regresiva llega hasta ahí; sin fin no sale).
     *
     * @return array{tz: string, off: list<string>, ends: string|null}
     */
    private static function store(Workspace $workspace, OnsiteWidget $widget): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $last = $today->addDays(60);
        $off = [];
        foreach (array_unique([$today->year, $last->year]) as $year) {
            foreach (array_keys(Holidays::forYear((string) ($workspace->country ?: 'CO'), $year)) as $date) {
                if ($date >= $today->format('Y-m-d') && $date <= $last->format('Y-m-d')) {
                    $off[] = (string) $date;
                }
            }
        }

        return ['tz' => $tz, 'off' => $off, 'ends' => $widget->ends_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Diseño como lo lee el paquete de widgets del tracker: `layout` es dónde va un popup
     * (centro, esquina o pantalla completa), `position` el lado o borde (barra, teaser,
     * WhatsApp), los colores planos (`bg`, `text`, `accent`, `accent_text`), `image` y
     * `image_layout` (solo texto, imagen arriba o a la izquierda).
     *
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>
     */
    public static function design(OnsiteWidget $widget, array $design): array
    {
        if ($widget->kind === 'web_chat') {
            // Chat de la web: un color de marca (`color`, también como `accent`) y el lado de la burbuja; desde la 0.26.0
            // el tema del panel (`mode`), la forma del botón, la foto del agente y la separación del borde (chat-web.md §7).
            $color = (string) ($design['color'] ?? '#4F46E5');
            $extras = $design + WidgetSchema::webChatExtras()['design'];

            return [
                'layout' => null, 'position' => (string) ($design['position'] ?? 'right'), 'display' => null,
                'bg' => '#FFFFFF', 'text' => '#111827', 'accent' => $color, 'accent_text' => '#FFFFFF',
                'image' => null, 'image_layout' => 'text_only', 'color' => $color,
                'mode' => (string) $extras['mode'], 'launcher' => (string) $extras['launcher'],
                'avatar' => is_string($extras['avatar_url']) && $extras['avatar_url'] !== '' ? $extras['avatar_url'] : null,
                'offset_bottom' => (int) $extras['offset_bottom'], 'offset_side' => (int) $extras['offset_side'],
                // 0.59.0 (plugin 0.1.21, chat-web.md §8): solo lo que cambia respecto a lo de fábrica.
            ] + LauncherStyle::publish('web_chat', $design, $color);
        }
        $theme = (array) ($design['theme'] ?? []);
        $position = (string) ($design['position'] ?? '');
        $overlay = in_array($position, ['center', 'corner', 'fullscreen'], true);
        $bg = (string) ($theme['background'] ?? '#FFFFFF');
        $accent = (string) ($theme['accent'] ?? '#4F46E5');

        // El texto y el del botón van legibles (4,5:1) sobre su fondo: un acento amarillo con texto blanco sale con
        // texto oscuro. Se corrige aquí y no en el navegador para no sumar peso a los paquetes (0.26.1, E6).
        return [
            'layout' => $overlay ? $position : null,
            'position' => $overlay ? ($position === 'corner' ? 'right' : null) : ($position !== '' ? $position : null),
            'display' => $widget->kind === 'quiz' ? ($design['display'] ?? 'popup') : null,
            'bg' => $bg,
            'text' => ReadableColor::on($bg, (string) ($theme['text'] ?? '#111827')),
            'accent' => $accent,
            'accent_text' => ReadableColor::on($accent, (string) ($theme['accent_text'] ?? '#FFFFFF')),
            'image' => $design['image_url'] ?? null,
            'image_layout' => (string) ($design['layout'] ?? 'text_only'),
        ] + (($vars = WidgetSchema::lookVars($design)) !== [] ? ['vars' => $vars] : [])
            // El botón de WhatsApp (0.59.0, plugin 0.1.21): solo lo que cambia respecto a lo de fábrica.
            + ($widget->kind === 'wa_widget' ? LauncherStyle::publish('wa_widget', $design) : []);
    }

    /**
     * Lo que el chat de la web necesita además del widget (§3.5): el nombre del agente, el WhatsApp para «Seguir por
     * WhatsApp» (si el widget lo ofrece y hay número), la política de privacidad y las casillas vigentes de correo y
     * WhatsApp (`{label, version}`, como las demás casillas) para «Déjanos tu WhatsApp o correo».
     *
     * Desde la 0.59.0, `hours` (con «En línea según el horario») y el nombre del agente que se escribió en el chat.
     *
     * @return array{agent_name: string, whatsapp_number: string|null, whatsapp_call: string|null, privacy_url: string|null, consent: array<string, array{label: string, version: string}|null>, hours?: array<string, mixed>|null}
     */
    public function chat(Workspace $workspace, OnsiteWidget $widget): array
    {
        $current = collect($this->texts->current($workspace))->keyBy('channel');
        $consent = [];
        foreach (['email', 'whatsapp'] as $channel) {
            $text = $current[$channel] ?? null;
            $consent[$channel] = is_array($text) ? ['label' => (string) $text['label'], 'version' => (string) $text['version']] : null;
        }
        $privacy = $workspace->getAttribute('privacy_policy_url');

        $content = WidgetSchema::variants($widget)[0]['content'];
        $name = trim((string) ($content['agent_name'] ?? ''));

        return [
            // 0.59.0: el nombre que se escribió en el chat manda sobre el del agente con IA (y lo ve también un plugin anterior).
            'agent_name' => $name !== '' ? $name : WebChat::agentName($workspace),
            'whatsapp_number' => $whatsapp = $this->chatWhatsApp($widget, $workspace),
            // «Llamar por WhatsApp» (0.36.0, plugin 0.1.13): el hub decide; el chat solo pinta el enlace.
            'whatsapp_call' => $whatsapp !== null && (bool) (WidgetSchema::variants($widget)[0]['content']['whatsapp_call'] ?? false)
                ? CallingAccount::callLink($workspace, $whatsapp) : null,
            'privacy_url' => is_string($privacy) && preg_match('#^https?://#i', $privacy) === 1 ? $privacy : null,
            'consent' => $consent,
        ] + ((bool) ($content['status_hours'] ?? false) ? ['hours' => self::chatHours($workspace, $content)] : []) + self::casesLink($workspace);
    }

    /**
     * El enlace a las peticiones, quejas y reclamos al pie del chat (0.91.0, plugin 0.1.32), si el negocio prendió el formulario y el enlace.
     *
     * @return array{cases_url: string, cases_label: string}|array{}
     */
    private static function casesLink(Workspace $workspace): array
    {
        $link = CaseForm::chatLink($workspace);

        return $link !== null ? ['cases_url' => $link['url'], 'cases_label' => $link['label']] : [];
    }

    /**
     * El estado de la cabecera según el horario del negocio (0.59.0, plugin 0.1.21): el mismo horario que el saludo del
     * botón de WhatsApp (`waHours`), con el subtítulo como texto de abierto y «Te respondemos {cuando}» (o el que se
     * escribió) fuera del horario. El navegador decide en la hora del negocio; sin horario, null (siempre en línea).
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>|null
     */
    private static function chatHours(Workspace $workspace, array $content): ?array
    {
        $open = trim((string) ($content['subtitle'] ?? ''));
        $closed = trim((string) ($content['offline_text'] ?? ''));

        return self::waHours($workspace, $open !== '' ? $open : __('Respondemos al instante'), $closed !== '' ? $closed : WidgetSchema::waExtras()['closed_text']);
    }

    /** El WhatsApp del negocio para el botón del chat, si el widget lo ofrece y hay número (WhatsAppNumber). */
    private function chatWhatsApp(OnsiteWidget $widget, ?Workspace $workspace = null): ?string
    {
        if (! (bool) (WidgetSchema::variants($widget)[0]['content']['whatsapp'] ?? false)) {
            return null;
        }
        $workspace ??= Workspace::query()->find($widget->workspace_id);

        return $workspace !== null ? WhatsAppNumber::digits($workspace, WhatsAppNumber::account(null)) : null;
    }

    /**
     * Textos legales vigentes de cada canal, para los formularios que no son widgets
     * (p. ej. «avísame» de M16): `[{channel, label, version}]`, la misma forma que las
     * casillas de cada widget.
     *
     * @return list<array{channel: string, label: string, version: string}>
     */
    public function legalConsents(Workspace $workspace): array
    {
        $out = array_map(fn (array $t) => ['channel' => (string) $t['channel'], 'label' => (string) $t['label'], 'version' => (string) $t['version']], $this->texts->current($workspace));
        $sms = $this->texts->latest($workspace, 'sms');
        if ($sms !== null) {
            $out[] = ['channel' => 'sms', 'label' => $sms->body, 'version' => $sms->version];
        }

        return $out;
    }

    /**
     * Las casillas del widget con el texto legal vigente de cada canal.
     *
     * @return list<array{channel: string, label: string, version: string}>
     */
    public function consents(Workspace $workspace, OnsiteWidget $widget): array
    {
        $channels = (array) ($widget->consent_config['channels'] ?? []);
        if ($channels === []) {
            return [];
        }
        $current = collect($this->texts->current($workspace))->keyBy('channel');
        $out = [];
        foreach ($channels as $channel) {
            $text = $current[$channel] ?? null;
            if ($text === null && is_string($channel)) {
                $latest = $this->texts->latest($workspace, $channel);
                $text = $latest !== null ? ['channel' => $channel, 'label' => $latest->body, 'version' => $latest->version] : null;
            }
            if (is_array($text)) {
                $out[] = ['channel' => (string) $text['channel'], 'label' => (string) $text['label'], 'version' => (string) $text['version']];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  list<array{channel: string, label: string, version: string}>  $consents
     * @return array<string, mixed>
     */
    private function content(OnsiteWidget $widget, array $content, array $consents, ?string $claimNumber = null): array
    {
        $content['consents'] = $consents;
        // Popup al nivel de Privy (0.30.0, W4 y W3): «No, gracias» (un widget guardado antes lo recibe de fábrica) y
        // «Recíbelo por WhatsApp» con el número que recibe los mensajes en el hub; sin número no se ofrece.
        if (in_array($widget->kind, WidgetSchema::DECLINE_KINDS, true) && ! array_key_exists('decline', $content)) {
            $content['decline'] = __('No, gracias');
        }
        $claim = (array) ($content['whatsapp_claim'] ?? []);
        if ($claimNumber !== null && (bool) ($claim['enabled'] ?? false)) {
            $defaults = WidgetSchema::claimDefaults($widget->kind);
            $content['claim'] = ['number' => $claimNumber, 'label' => (string) ($claim['label'] ?? '') ?: $defaults['label'], 'text' => (string) ($claim['text'] ?? '') ?: $defaults['text']];
        }
        unset($content['whatsapp_claim']);
        if ($widget->kind === 'two_step' && is_array($content['step2'] ?? null)) {
            // Pasos del formulario como los recorre el tracker: los campos, textos y casillas de cada
            // paso (la de correo junto al correo y las de WhatsApp o SMS junto al celular). `no` es el
            // botón para saltarse el segundo paso: la persona ve igual el resultado del primero.
            $step2 = (array) $content['step2'];
            $content['steps'] = [
                ['title' => $content['title'] ?? '', 'body' => $content['body'] ?? '', 'fields' => $content['fields'] ?? [], 'consents' => self::consentsFor((array) ($content['fields'] ?? []), $consents),
                    'cta' => $content['cta'] ?? '', 'success' => $content['success'] ?? ''],
                ['title' => $step2['title'] ?? '', 'body' => $step2['body'] ?? '', 'fields' => $step2['fields'] ?? [], 'consents' => self::consentsFor((array) ($step2['fields'] ?? []), $consents),
                    'cta' => $step2['cta'] ?? '', 'success' => $step2['success'] ?? '', 'no' => (string) ($step2['skip'] ?? '')],
            ];
        }
        if ($widget->kind === 'quiz' && (bool) ($content['contact_optional'] ?? false)) {
            // Con el contacto opcional, la persona puede ver su resultado sin dejar sus datos.
            $content['fields'] = array_map(fn ($f) => is_array($f) ? ['required' => false] + $f : $f, (array) ($content['fields'] ?? []));
        }
        if ($widget->kind === 'spin_wheel') {
            // Solo las etiquetas: las probabilidades y los cupones quedan en el hub.
            $content['slices'] = array_map(fn (array $p) => ['key' => (string) $p['key'], 'label' => (string) $p['label']], (array) ($widget->coupon_config['prizes'] ?? []));
        }
        if ($widget->kind === 'web_chat') {
            // Un chat guardado antes de la 0.26.0 se ve con lo nuevo de fábrica (chat-web.md §7).
            $content += WidgetSchema::webChatExtras()['content'];
            unset($content['verify'], $content['verify_actions']); // lo decide el hub en cada mensaje (0.90.0, `Verify\ChatIdentity`)
        }
        unset($content['wa'], $content['step2']);

        return $content;
    }

    /**
     * El WhatsApp de «Recíbelo por WhatsApp» (solo dígitos): el de la cuenta conectada por defecto, la que recibe los
     * mensajes en el hub (sin ella el mensaje no llegaría y nadie entregaría el cupón). Null si el widget no lo lleva.
     */
    private static function claimNumber(Workspace $workspace, OnsiteWidget $widget): ?string
    {
        if (! WidgetSchema::claimEnabled($widget)) {
            return null;
        }
        $account = WhatsAppNumber::account(null);

        return $account !== null ? WhatsAppNumber::digits($workspace, $account) : null;
    }

    /**
     * Casillas que van con unos campos: la de correo con el campo de correo y las de
     * WhatsApp y SMS con el de celular.
     *
     * @param  array<int|string, mixed>  $fields
     * @param  list<array{channel: string, label: string, version: string}>  $consents
     * @return list<array{channel: string, label: string, version: string}>
     */
    private static function consentsFor(array $fields, array $consents): array
    {
        $keys = array_map(fn ($f) => is_array($f) ? (string) ($f['key'] ?? '') : '', $fields);
        $channels = array_merge(in_array('email', $keys, true) ? ['email'] : [], in_array('phone', $keys, true) ? ['whatsapp', 'sms'] : []);

        return array_values(array_filter($consents, fn (array $c) => in_array($c['channel'], $channels, true)));
    }
}
