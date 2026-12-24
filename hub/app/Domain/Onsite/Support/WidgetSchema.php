<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Onsite\Models\OnsiteWidget;

/**
 * Forma de la configuración de un widget (M12) y sus valores por defecto por tipo.
 * La valida y normaliza WidgetValidator; la publica PublicWidgetConfig.
 *
 * - `targeting`: disparador, páginas, tipos de página, dispositivos, UTM, referido,
 *   países, ciudades (0.55.0), segmentos, valor del carrito, visitante nuevo, suscriptores y frecuencia.
 * - `variants`: `[{key, weight, design, content}]`; la primera es la base (se copia en
 *   `design` y `content`).
 * - `consent_config`: `{channels, double_opt_in, template_id}`.
 * - `coupon_config`: `{enabled, kind, amount, expires_in_days, prefix, minimum_amount}`
 *   o, en la ruleta, `{prizes: [{key, label, weight, coupon|null}]}`.
 */
final class WidgetSchema
{
    public const TRIGGERS = ['exit_intent', 'time', 'scroll', 'immediate', 'click'];

    /** Tipos de página del contrato (eventos.md §3). El checkout nunca muestra widgets. */
    public const PAGE_TYPES = ['home', 'product', 'category', 'cart', 'thankyou', 'search', 'account', 'blog', 'landing', 'other'];

    public const DEVICES = ['mobile', 'desktop', 'tablet'];

    public const FIELD_KEYS = ['email' => 'email', 'phone' => 'tel', 'first_name' => 'text', 'last_name' => 'text'];

    public const CONSENT_CHANNELS = ['email', 'whatsapp', 'sms'];

    public const COUPON_KINDS = ['percent', 'fixed_cart', 'free_shipping'];

    public const POSITIONS = [
        'popup' => ['center', 'corner', 'fullscreen'],
        'bar' => ['top', 'bottom'],
        'teaser' => ['left', 'right'],
        'wa_widget' => ['right', 'left'],
        'web_chat' => ['right', 'left'],
        'store_bar' => ['top', 'bottom'],
    ];

    /**
     * Conversión en la tienda (0.55.0, modulos.md M12): los modos de la barra de la tienda. `free_shipping` cuenta lo que
     * falta para el envío gratis con el carrito real; `ships_today` dice cuánto queda para que el pedido salga hoy según
     * la hora de corte y los días de despacho (sin festivos); `countdown` cuenta hasta el fin real del widget (`ends_at`),
     * nunca una cuenta que se reinicia.
     */
    public const STORE_BAR_MODES = ['free_shipping', 'ships_today', 'countdown'];

    /**
     * Lo que puede mostrar el widget de popularidad: unidades vendidas en pedidos pagados en 30 o 7 días, o vistas de la
     * ficha en 30 días (`products.purchases_30d`, `purchases_7d` y `views_30d`). Nunca se dice «personas».
     */
    public const POPULARITY_METRICS = ['sold_30d', 'sold_7d', 'views_30d'];

    /** La popularidad nunca muestra una cifra menor que esta (tampoco la publica `/p/{clave}/popularity`). */
    public const POPULARITY_FLOOR = 3;

    /** Hasta cuántas ciudades lleva la regla por ciudad de un widget (0.55.0). */
    public const MAX_CITIES = 30;

    /**
     * Estilos de diseño (0.34.0, revisión de módulos W11): la forma de los diálogos y formularios. `classic` es la de
     * siempre (no se guarda ni se publica); los demás llegan al navegador como variables CSS fijas (`styleVars`).
     */
    public const STYLES = ['classic', 'rounded', 'square', 'bold'];

    /** Los que llevan imagen (`design.layout` e `image_url`); se puede subir desde el editor (0.34.0, W11). */
    public const IMAGE_KINDS = ['popup', 'two_step', 'referral_welcome', 'embedded_form'];

    /** Los que suben imágenes desde el editor: los de arriba y el quiz, por las fotos de sus opciones (0.34.0, W12). */
    public const UPLOAD_KINDS = [...self::IMAGE_KINDS, 'quiz'];

    /** Los tipos que se pintan con el formulario compartido del navegador (tracker/widgets/lib/forms.ts). */
    public const STYLE_KINDS = ['popup', 'two_step', 'referral_welcome', 'spin_wheel', 'quiz', 'embedded_form'];

    /**
     * Las variables CSS de un estilo, tal como las lee `forms.ts`: radio del cuadro (`--r`), del botón (`--br`) y de los
     * campos (`--ir`), sombra (`--sh`), franja de arriba (`--bt`) y el texto del botón (`--tt`, `--fw`). Salen de esta
     * tabla, nunca de lo que escribe el cliente.
     *
     * @return array<string, string>
     */
    public static function styleVars(?string $style): array
    {
        return match ($style) {
            'rounded' => ['--r' => '24px', '--br' => '999px', '--ir' => '999px'],
            'square' => ['--r' => '0', '--br' => '0', '--ir' => '0', '--sh' => 'none'],
            'bold' => ['--r' => '6px', '--br' => '6px', '--ir' => '6px', '--bt' => '6px solid var(--a)', '--tt' => 'uppercase', '--fw' => '800'],
            default => [],
        };
    }

    /**
     * Ajustes finos del diseño (0.59.0, modulos.md M12): `design.look` afina la forma del estilo elegido y suma tamaño,
     * fondo, letra y alineación. Cada llave es opcional y solo se guarda si se cambió; sus valores salen de estas tablas,
     * nunca de lo que escribe el cliente. Los de forma (`corners`, `button`, `shadow`, `stripe`, `caps`) los lee el plugin
     * desde el 0.1.12 (`PluginRelease::STORE_WIDGETS_V3`); los de `LOOK_NEW` (`width`, `backdrop`, `font`, `align`), desde
     * el 0.1.21 (`PluginRelease::WIDGET_LOOK`). Un plugin anterior ignora la variable y deja el valor de siempre.
     */
    public const LOOK = [
        'button' => ['match', 'pill', 'square'],
        'shadow' => ['none', 'soft', 'strong'],
        'width' => ['narrow', 'normal', 'wide'],
        'backdrop' => ['none', 'light', 'normal', 'dark'],
        'font' => ['site', 'system', 'serif'],
        'align' => ['start', 'center'],
    ];

    /** Los ajustes finos que necesitan el plugin 0.1.21 (`PluginRelease::WIDGET_LOOK`). */
    public const LOOK_NEW = ['width', 'backdrop', 'font', 'align'];

    /** Radio del cuadro en píxeles (`look.corners`). */
    public const LOOK_CORNERS = ['min' => 0, 'max' => 32];

    /**
     * Las variables CSS del diseño: las del estilo (`styleVars`) y, encima, las de los ajustes finos (`look`). Con un
     * estilo y sin ajustes, lo mismo que antes; sin estilo ni ajustes, nada (el contrato del clásico no cambia).
     *
     * @param  array<string, mixed>  $design
     * @return array<string, string>
     */
    public static function lookVars(array $design): array
    {
        $vars = self::styleVars(is_string($design['style'] ?? null) ? $design['style'] : null);
        $look = is_array($design['look'] ?? null) ? $design['look'] : [];
        if (isset($look['corners']) && is_int($look['corners'])) {
            $r = max(self::LOOK_CORNERS['min'], min(self::LOOK_CORNERS['max'], $look['corners']));
            $vars['--r'] = $r === 0 ? '0' : $r.'px';
            // Los campos siguen al cuadro sin pasar de 12 px; con el estilo redondeado ya eran píldora.
            if (($vars['--ir'] ?? '') !== '999px') {
                $vars['--ir'] = min($r, 12) === 0 ? '0' : min($r, 12).'px';
            }
        }
        $button = $look['button'] ?? null;
        if ($button === 'pill') {
            $vars['--br'] = '999px';
        } elseif ($button === 'square') {
            $vars['--br'] = '0';
        } elseif ($button === 'match') {
            $r = isset($look['corners']) && is_int($look['corners']) ? min($look['corners'], 12) : 8;
            $vars['--br'] = $r === 0 ? '0' : $r.'px';
        }
        $shadow = $look['shadow'] ?? null;
        if ($shadow === 'none') {
            $vars['--sh'] = 'none';
        } elseif ($shadow === 'soft') {
            $vars['--sh'] = '0 8px 24px rgba(0,0,0,.14)';
        } elseif ($shadow === 'strong') {
            $vars['--sh'] = '0 24px 64px rgba(0,0,0,.38)';
        }
        if (array_key_exists('stripe', $look) && is_bool($look['stripe'])) {
            // Sin franja vuelve el borde de siempre (el formulario incrustado conserva su línea arriba).
            if ($look['stripe']) {
                $vars['--bt'] = '6px solid var(--a)';
            } else {
                unset($vars['--bt']);
            }
        }
        if (array_key_exists('caps', $look) && is_bool($look['caps'])) {
            $vars['--tt'] = $look['caps'] ? 'uppercase' : 'none';
        }
        $width = $look['width'] ?? null;
        if ($width === 'narrow') {
            $vars['--w'] = '380px';
            $vars['--wi'] = '640px';
        } elseif ($width === 'wide') {
            $vars['--w'] = '520px';
            $vars['--wi'] = '820px';
        }
        $vars += match ($look['backdrop'] ?? null) {
            'none' => ['--ov' => 'transparent'],
            'light' => ['--ov' => 'rgba(17,24,39,.3)'],
            'dark' => ['--ov' => 'rgba(17,24,39,.78)'],
            default => [],
        };
        $vars += match ($look['font'] ?? null) {
            'system' => ['--ff' => 'system-ui,-apple-system,"Segoe UI",Roboto,sans-serif'],
            'serif' => ['--ff' => 'Georgia,"Times New Roman",serif'],
            default => [],
        };
        if (($look['align'] ?? null) === 'center') {
            $vars['--ta'] = 'center';
        }

        return $vars;
    }

    /** Popup al nivel de Privy (0.30.0, W4): los diálogos con «No, gracias», que cierra y respeta la frecuencia. */
    public const DECLINE_KINDS = ['popup', 'two_step', 'referral_welcome', 'spin_wheel', 'teaser'];

    /** «Recíbelo por WhatsApp» (0.30.0, W3): solo los que dan cupón o premio. */
    public const CLAIM_KINDS = ['popup', 'teaser', 'spin_wheel'];

    /** Chat de la web (0.21.0, docs/diseno/chat-web.md §3.5): largos de sus textos (`launcher_text` desde la 0.26.0). */
    public const WEB_CHAT_TEXTS = ['title' => 60, 'subtitle' => 80, 'greeting' => 300, 'placeholder' => 60, 'launcher_text' => 30];

    /** Chat de la web (0.26.0, chat-web.md §7): tema del panel, forma del botón y cuándo ofrecer dejar el contacto. */
    public const WEB_CHAT_MODES = ['light', 'dark', 'auto'];

    /** Redondo, cuadrado redondeado (0.59.0) o píldora con texto (`LauncherStyle::SHAPES`). */
    public const WEB_CHAT_LAUNCHERS = LauncherStyle::SHAPES;

    /**
     * Textos que se pueden cambiar desde la 0.59.0 (chat-web.md §8): el nombre del agente en el chat (vacío: el del agente
     * con IA o el del negocio), la línea de estado fuera del horario (con `{cuando}`, como el botón de WhatsApp) y los de
     * las tarjetas de WhatsApp, del contacto y de la calificación. Vacío es el de fábrica, y solo se guardan y se publican
     * si se escriben: un chat de antes publica lo mismo.
     */
    public const WEB_CHAT_MORE_TEXTS = ['agent_name' => 40, 'offline_text' => 80, 'whatsapp_title' => 60, 'whatsapp_body' => 120,
        'contact_title' => 60, 'contact_body' => 140, 'rating_title' => 60, 'rating_body' => 140];

    /** `handoff`: cuando una persona toma el chat o no hay nadie; `early`: después de la primera respuesta; `off`: solo en el menú. */
    public const WEB_CHAT_CONTACT = ['handoff', 'early', 'off'];

    /** Preguntas sugeridas de la pantalla de inicio: hasta 4, de hasta 60 caracteres. */
    public const WEB_CHAT_SUGGESTIONS = 4;

    public const WEB_CHAT_SUGGESTION_LENGTH = 60;

    /** Separación de la burbuja con el borde de la pantalla, en px. */
    public const WEB_CHAT_OFFSET = ['min' => 8, 'max' => 160, 'default' => 20];

    /**
     * Lo que el chat de la web usa cuando el widget se guardó antes de la 0.26.0 (sin esas llaves): un widget viejo se
     * ve con el diseño nuevo sin que nadie lo edite. Una lista de sugerencias vacía guardada a propósito se respeta.
     *
     * @return array{design: array<string, mixed>, content: array<string, mixed>}
     */
    public static function webChatExtras(): array
    {
        return [
            'design' => ['mode' => 'light', 'launcher' => 'icon', 'avatar_url' => null,
                'offset_bottom' => self::WEB_CHAT_OFFSET['default'], 'offset_side' => self::WEB_CHAT_OFFSET['default']],
            'content' => ['launcher_text' => __('¿Te ayudamos?'), 'suggestions' => self::webChatSuggestions(),
                'contact' => 'handoff', 'rating' => true, 'sound' => true, 'verify' => false, 'verify_actions' => []],
        ];
    }

    /**
     * Lo nuevo del botón de WhatsApp (0.30.0, revisión de módulos W9) dentro de `content.wa`: el color (`whatsapp`, el
     * verde de siempre; `brand`, el del kit de marca, o desde la 0.59.0 `custom`, el `design.launcher_bg` que eligió, con
     * `LauncherStyle::customColors`), el saludo según el horario del negocio (`greeting`, con
     * `open_text` y `closed_text`, que lleva `{cuando}`: «hoy a las 8:00», «mañana a las 8:00» o «el lunes a las 8:00») y
     * el texto prellenado en la ficha de un producto (`product`, con `product_text` y sus `{producto}` y `{url}`). Un
     * botón guardado antes no tiene saludo ni producto hasta que se edita (`WidgetValidator` llena lo que falta con
     * `false`); uno nuevo sale con los dos.
     *
     * @return array{color: string, greeting: bool, open_text: string, closed_text: string, product: bool, product_text: string}
     */
    public static function waExtras(): array
    {
        return ['color' => 'whatsapp', 'greeting' => true, 'open_text' => __('Te respondemos en minutos'),
            'closed_text' => __('Te respondemos {cuando}'), 'product' => true, 'product_text' => __('Hola, me interesa {producto}: {url}'),
            // «Llamar por WhatsApp» (0.36.0): apagado de fábrica; sale solo si el número tiene las llamadas activas.
            'call' => false];
    }

    /** @return list<string> las preguntas sugeridas de fábrica (sirven a una tienda y a un negocio de servicios) */
    public static function webChatSuggestions(): array
    {
        return [__('¿Qué medios de pago aceptan?'), __('¿Cuáles son sus horarios?'), __('Quiero hablar con una persona')];
    }

    /**
     * Los textos de fábrica de cada modo de la barra de la tienda (0.55.0); el panel los pone al cambiar de modo.
     * `{faltan}` es lo que falta para el envío gratis y `{minimo}` el monto; `{tiempo}` lo que queda y `{dia}` el
     * siguiente día de despacho («mañana», «el lunes»).
     *
     * @return array{text: string, done_text: string}
     */
    public static function storeBarTexts(string $mode): array
    {
        return match ($mode) {
            'ships_today' => ['text' => __('Pide en las próximas {tiempo} y sale hoy'), 'done_text' => __('Pide hoy y sale {dia}')],
            'countdown' => ['text' => __('La promo termina en {tiempo}'), 'done_text' => ''],
            default => ['text' => __('Te faltan {faltan} para el envío gratis'), 'done_text' => __('¡Tu pedido ya tiene envío gratis!')],
        };
    }

    /**
     * Los textos de fábrica de la popularidad por métrica (0.55.0), con `{n}`: unidades vendidas o visitas, nunca personas.
     *
     * @return array<string, string>
     */
    public static function popularityTexts(): array
    {
        return [
            'sold_30d' => __('Se vendieron {n} en los últimos 30 días'),
            'sold_7d' => __('Se vendieron {n} en los últimos 7 días'),
            'views_30d' => __('{n} visitas en los últimos 30 días'),
        ];
    }

    /**
     * Una ciudad como se compara en el navegador (`lib/targeting.ts`): en minúsculas, sin tildes ni diéresis (la ñ queda
     * como n, igual que con `normalize('NFD')`) y sin espacios de sobra.
     */
    public static function city(string $city): string
    {
        $city = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $city)));

        return (string) preg_replace('/\p{Mn}/u', '', \Normalizer::normalize($city, \Normalizer::FORM_D) ?: $city);
    }

    /** @return array<string, mixed> */
    public static function defaults(string $kind, string $brand = ''): array
    {
        $email = ['key' => 'email', 'type' => 'email', 'required' => true, 'label' => __('Tu correo')];
        $phone = ['key' => 'phone', 'type' => 'tel', 'required' => true, 'label' => __('Tu WhatsApp')];
        $name = ['key' => 'first_name', 'type' => 'text', 'required' => false, 'label' => __('Tu nombre')];
        $theme = ['background' => '#FFFFFF', 'text' => '#111827', 'accent' => '#4F46E5', 'accent_text' => '#FFFFFF'];
        $frequency = ['max_views' => 2, 'cooldown_days' => 7];
        $targeting = [
            'trigger' => ['type' => 'time', 'value' => 8],
            'pages' => ['include' => [], 'exclude' => []],
            'page_types' => [], 'devices' => [], 'new_visitors' => null, 'utm' => [], 'referral' => false,
            'countries' => [], 'cities' => [], 'segments' => [], 'cart_value_min' => null, 'hide_for_subscribers' => true, 'frequency' => $frequency,
        ];
        // Conversión en la tienda (0.55.0): no piden datos ni dan cupón, salen enseguida y sin límite de vistas.
        $none = ['channels' => [], 'double_opt_in' => false, 'template_id' => null];
        $always = ['trigger' => ['type' => 'immediate', 'value' => null], 'hide_for_subscribers' => false, 'frequency' => ['max_views' => 0, 'cooldown_days' => 0]];
        // Los textos dicen que el cupón se recibe (sale en la pantalla), nunca que se envía: el envío depende del
        // consentimiento y la plantilla (0.78.0). `first_purchase_only`: solo para quien no ha comprado.
        $gift = ['enabled' => true, 'first_purchase_only' => false, 'kind' => 'percent', 'amount' => '10', 'expires_in_days' => 7, 'prefix' => 'BIENVENIDA', 'minimum_amount' => null];

        $config = match ($kind) {
            'popup' => [
                'design' => ['position' => 'center', 'layout' => 'image_left', 'image_url' => null, 'theme' => $theme],
                'content' => ['title' => __('10% en tu primera compra'), 'body' => __('Déjanos tu WhatsApp y recibe tu cupón al instante.'),
                    'fields' => [$name, $phone], 'cta' => __('Quiero mi cupón'), 'success' => __('¡Listo! Tu cupón es {{codigo}}'), 'footer' => '',
                    'decline' => __('No, gracias'), 'whatsapp_claim' => self::claimDefaults('popup')],
                'consent' => ['channels' => ['whatsapp'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['first_purchase_only' => true] + $gift,
            ],
            'embedded_form' => [
                'design' => ['layout' => 'text_only', 'image_url' => null, 'theme' => $theme],
                'content' => ['title' => __('Suscríbete'), 'body' => __('Recibe novedades y ofertas antes que nadie.'),
                    'fields' => [$name, $email], 'cta' => __('Suscribirme'), 'success' => __('¡Gracias por suscribirte!'), 'footer' => ''],
                'consent' => ['channels' => ['email'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => ['trigger' => ['type' => 'immediate', 'value' => null], 'hide_for_subscribers' => false, 'frequency' => ['max_views' => 0, 'cooldown_days' => 0]],
            ],
            'bar' => [
                'design' => ['position' => 'top', 'theme' => ['background' => '#111827', 'text' => '#FFFFFF', 'accent' => '#FACC15', 'accent_text' => '#111827']],
                'content' => ['title' => __('Envío gratis desde $150.000. Suscríbete y recibe 10%.'), 'body' => '',
                    'fields' => [$email], 'cta' => __('Quiero el 10%'), 'success' => __('Tu cupón: {{codigo}}'), 'footer' => '', 'url' => ''],
                'consent' => ['channels' => ['email'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => $gift,
                'targeting' => ['trigger' => ['type' => 'immediate', 'value' => null]],
            ],
            'spin_wheel' => [
                'design' => ['position' => 'center', 'theme' => $theme],
                'content' => ['title' => __('Gira la ruleta y gana'), 'body' => __('Escribe tu WhatsApp, gira y descubre tu premio.'),
                    'fields' => [$phone], 'cta' => __('Girar'), 'success' => __('¡Ganaste {{premio}}! Tu cupón es {{codigo}}'),
                    'lose' => __('Esta vez no hubo premio. ¡Gracias por participar!'), 'footer' => '',
                    'decline' => __('No, gracias'), 'whatsapp_claim' => self::claimDefaults('spin_wheel')],
                'consent' => ['channels' => ['whatsapp'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['prizes' => [
                    ['key' => 'p5', 'label' => '5%', 'weight' => 50, 'coupon' => ['kind' => 'percent', 'amount' => '5', 'expires_in_days' => 3, 'prefix' => 'RULETA', 'minimum_amount' => null]],
                    ['key' => 'p10', 'label' => '10%', 'weight' => 30, 'coupon' => ['kind' => 'percent', 'amount' => '10', 'expires_in_days' => 3, 'prefix' => 'RULETA', 'minimum_amount' => null]],
                    ['key' => 'envio', 'label' => __('Envío gratis'), 'weight' => 15, 'coupon' => ['kind' => 'free_shipping', 'amount' => '0', 'expires_in_days' => 3, 'prefix' => 'RULETA', 'minimum_amount' => null]],
                    ['key' => 'p20', 'label' => '20%', 'weight' => 5, 'coupon' => ['kind' => 'percent', 'amount' => '20', 'expires_in_days' => 3, 'prefix' => 'RULETA', 'minimum_amount' => null]],
                ]],
                'targeting' => ['trigger' => ['type' => 'exit_intent', 'value' => null]],
            ],
            'teaser' => [
                'design' => ['position' => 'left', 'theme' => $theme],
                'content' => ['title' => __('¿Quieres 10%?'), 'body' => __('Déjanos tu correo y recíbelo al instante.'),
                    'fields' => [$email], 'cta' => __('Lo quiero'), 'success' => __('Tu cupón: {{codigo}}'), 'footer' => '', 'teaser' => __('10% de regalo'),
                    'decline' => __('No, gracias'), 'whatsapp_claim' => self::claimDefaults('teaser')],
                'consent' => ['channels' => ['email'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => $gift,
                'targeting' => ['trigger' => ['type' => 'immediate', 'value' => null]],
            ],
            'two_step' => [
                'design' => ['position' => 'center', 'layout' => 'image_left', 'image_url' => null, 'theme' => $theme],
                'content' => ['title' => __('10% en tu primera compra'), 'body' => __('Escribe tu correo para recibir el cupón.'),
                    'fields' => [$email], 'cta' => __('Continuar'), 'success' => __('Tu cupón es {{codigo}}'), 'footer' => '', 'decline' => __('No, gracias'),
                    'step2' => ['title' => __('¿Quieres recibir también nuestras ofertas por WhatsApp?'), 'body' => __('Te avisamos de ofertas y del estado de tus pedidos.'),
                        'fields' => [$phone], 'cta' => __('Sí, por WhatsApp'), 'success' => __('¡Listo! Ya estás en la lista.'), 'skip' => __('No, gracias')]],
                'consent' => ['channels' => ['email', 'whatsapp'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['first_purchase_only' => true] + $gift,
            ],
            'quiz' => [
                'design' => ['position' => 'center', 'display' => 'popup', 'theme' => $theme],
                'content' => ['title' => __('Encuentra tu producto ideal'), 'body' => __('Responde unas preguntas cortas y te recomendamos lo mejor para ti.'),
                    'fields' => [$name, $email], 'cta' => __('Ver mi resultado'), 'success' => __('Esto es lo que te recomendamos'), 'footer' => '',
                    'start' => __('Empezar'), 'contact_optional' => false],
                'consent' => ['channels' => ['email'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => ['trigger' => ['type' => 'click', 'value' => null], 'hide_for_subscribers' => false],
            ],
            'wa_widget' => [
                'design' => ['position' => 'right', 'theme' => ['background' => '#25D366', 'text' => '#FFFFFF', 'accent' => '#25D366', 'accent_text' => '#FFFFFF']]
                    + LauncherStyle::defaults('wa_widget'),
                'content' => ['title' => __('¿Te ayudamos? Escríbenos'), 'body' => '', 'fields' => [], 'cta' => __('Abrir WhatsApp'), 'success' => '', 'footer' => '',
                    'wa' => ['number' => '', 'text' => __('Hola, quiero información')] + self::waExtras()],
                'consent' => ['channels' => [], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => ['trigger' => ['type' => 'immediate', 'value' => null], 'hide_for_subscribers' => false, 'frequency' => ['max_views' => 0, 'cooldown_days' => 0]],
            ],
            // Chat con el agente (0.21.0): flotante, siempre visible (sin disparador) y sin formulario: el contacto lo deja
            // en el chat (`/p/{clave}/chat/contact`) con las casillas de consentimiento vigentes.
            'web_chat' => [
                'design' => ['position' => 'right', 'color' => '#4F46E5'] + self::webChatExtras()['design'] + LauncherStyle::defaults('web_chat'),
                'content' => ['title' => __('Chatea con nosotros'), 'subtitle' => __('Respondemos al instante'), 'greeting' => __('¡Hola! ¿En qué te ayudo?'),
                    'placeholder' => __('Escribe tu mensaje…'), 'whatsapp' => true, 'status_hours' => false,
                    'proactive' => ['enabled' => true, 'delay' => 30, 'page_types' => ['product', 'cart'], 'text' => __('¿Te ayudo a elegir?')]]
                    + self::webChatExtras()['content'],
                'consent' => ['channels' => [], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => ['trigger' => ['type' => 'immediate', 'value' => null], 'hide_for_subscribers' => false, 'frequency' => ['max_views' => 0, 'cooldown_days' => 0]],
            ],
            'referral_welcome' => [
                'design' => ['position' => 'center', 'layout' => 'text_only', 'image_url' => null, 'theme' => $theme],
                'content' => ['title' => __('Tu amigo te regaló un descuento'), 'body' => __('Déjanos tu WhatsApp y recibe el regalo para tu primera compra.'),
                    'fields' => [$name, $phone], 'cta' => __('Recibir mi regalo'), 'success' => __('¡Listo! Tu cupón es {{codigo}}'), 'footer' => '',
                    'decline' => __('No, gracias')],
                'consent' => ['channels' => ['whatsapp'], 'double_opt_in' => false, 'template_id' => null],
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => ['trigger' => ['type' => 'time', 'value' => 3], 'referral' => true, 'new_visitors' => null, 'hide_for_subscribers' => true],
            ],
            'store_bar' => [
                'design' => ['position' => 'top', 'theme' => ['background' => '#111827', 'text' => '#FFFFFF', 'accent' => '#22C55E', 'accent_text' => '#FFFFFF']],
                'content' => ['mode' => 'free_shipping'] + self::storeBarTexts('free_shipping')
                    + ['amount' => null, 'cutoff' => '14:00', 'ship_days' => [1, 2, 3, 4, 5], 'cta' => '', 'url' => ''],
                'consent' => $none,
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => $always,
            ],
            'sticky_buy' => [
                'design' => ['theme' => $theme],
                'content' => ['cta' => __('Agregar al carrito'), 'show_price' => true],
                'consent' => $none,
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => $always + ['page_types' => ['product'], 'devices' => ['mobile']],
            ],
            'cart_suggest' => [
                'design' => ['theme' => $theme],
                'content' => ['title' => __('Combínalo con'), 'cta' => __('Agregar'), 'limit' => 3],
                'consent' => $none,
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => $always,
            ],
            'popularity' => [
                'design' => ['theme' => ['background' => '#FFFFFF', 'text' => '#B45309', 'accent' => '#B45309', 'accent_text' => '#FFFFFF']],
                'content' => ['metric' => 'sold_30d', 'min' => 5, 'text' => self::popularityTexts()['sold_30d']],
                'consent' => $none,
                'coupon' => ['enabled' => false] + $gift,
                'targeting' => $always + ['page_types' => ['product']],
            ],
            default => throw new \InvalidArgumentException("Tipo de widget desconocido: {$kind}"),
        };

        return [
            'targeting' => array_replace($targeting, $config['targeting'] ?? []),
            'design' => $config['design'],
            'content' => $config['content'],
            'consent_config' => $config['consent'],
            'coupon_config' => $config['coupon'],
            'quiz' => $kind === 'quiz' ? self::sampleQuiz() : null,
        ];
    }

    /** @return array{questions: list<array<string, mixed>>, outcomes: array<string, mixed>} */
    public static function sampleQuiz(): array
    {
        return [
            'questions' => [
                ['id' => 'q1', 'text' => __('¿Para qué lo necesitas?'), 'attribute' => 'quiz_uso', 'options' => [
                    ['key' => 'casa', 'label' => __('Para mi casa'), 'next' => 'q2'],
                    ['key' => 'negocio', 'label' => __('Para mi negocio'), 'next' => 'q2'],
                ]],
                ['id' => 'q2', 'text' => __('¿Qué es lo más importante para ti?'), 'attribute' => 'quiz_prioridad', 'options' => [
                    ['key' => 'precio', 'label' => __('El precio'), 'next' => 'end'],
                    ['key' => 'calidad', 'label' => __('La calidad'), 'next' => 'end'],
                ]],
            ],
            'outcomes' => [
                'rules' => [],
                'fallback' => ['products' => ['product_ids' => [], 'category_ids' => [], 'brands' => [], 'max_price' => null, 'kind' => 'trending'], 'message' => ''],
                'limit' => 4,
            ],
        ];
    }

    /** ¿El widget entrega cupón (regalo fijo o premio de la ruleta)? */
    public static function givesCoupon(OnsiteWidget $widget): bool
    {
        $config = $widget->coupon_config ?? [];
        if ($widget->kind === 'spin_wheel') {
            foreach ((array) ($config['prizes'] ?? []) as $prize) {
                if (is_array($prize) && is_array($prize['coupon'] ?? null)) {
                    return true;
                }
            }

            return false;
        }

        return (bool) ($config['enabled'] ?? false);
    }

    /**
     * «Recíbelo por WhatsApp» de fábrica (0.30.0, W3): el botón y el mensaje prellenado, al que el navegador suma
     * «(ref: W…)».
     *
     * @return array{enabled: bool, label: string, text: string}
     */
    public static function claimDefaults(string $kind): array
    {
        return $kind === 'spin_wheel'
            ? ['enabled' => true, 'label' => __('Recibe tu premio por WhatsApp'), 'text' => __('Hola, quiero girar la ruleta')]
            : ['enabled' => true, 'label' => __('Recíbelo por WhatsApp'), 'text' => __('Hola, quiero mi cupón')];
    }

    /** ¿Alguna variante ofrece «Recíbelo por WhatsApp»? Solo en los tipos que lo llevan y si el widget da cupón o premio. */
    public static function claimEnabled(OnsiteWidget $widget): bool
    {
        if (! in_array($widget->kind, self::CLAIM_KINDS, true) || ! self::givesCoupon($widget)) {
            return false;
        }
        foreach (self::variants($widget) as $variant) {
            if ((bool) ($variant['content']['whatsapp_claim']['enabled'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Variantes completas (la primera es la base).
     *
     * @return list<array{key: string, weight: int, design: array<string, mixed>, content: array<string, mixed>}>
     */
    public static function variants(OnsiteWidget $widget): array
    {
        $out = [];
        foreach ((array) ($widget->variants ?? []) as $variant) {
            if (! is_array($variant) || ! is_string($variant['key'] ?? null)) {
                continue;
            }
            $out[] = [
                'key' => $variant['key'],
                'weight' => max(0, (int) ($variant['weight'] ?? 0)),
                'design' => is_array($variant['design'] ?? null) ? $variant['design'] : ($widget->design ?? []),
                'content' => is_array($variant['content'] ?? null) ? $variant['content'] : ($widget->content ?? []),
            ];
        }

        return $out !== [] ? $out : [['key' => 'a', 'weight' => 100, 'design' => $widget->design ?? [], 'content' => $widget->content ?? []]];
    }

    /**
     * La variante pedida, o la base si no existe.
     *
     * @return array{key: string, weight: int, design: array<string, mixed>, content: array<string, mixed>}
     */
    public static function variant(OnsiteWidget $widget, ?string $key): array
    {
        $variants = self::variants($widget);
        foreach ($variants as $variant) {
            if ($variant['key'] === $key) {
                return $variant;
            }
        }

        return $variants[0];
    }
}
