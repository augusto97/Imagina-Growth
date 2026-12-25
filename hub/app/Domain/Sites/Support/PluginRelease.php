<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Domain\Sites\Models\Site;
use ZipArchive;

/**
 * Versiones del plugin que conoce el hub (connector/CLAUDE.md §15, api-connector.md §5.1):
 * - la mínima compatible y la última, que viajan en `/v1/s/config` para que el plugin avise en el admin de WordPress
 *   sin pedir nada más al hub (`forSite`);
 * - la que trae este paquete en `public/downloads/imagina-growth-connector.zip` (la que descargan los clientes desde
 *   el panel; en desarrollo, la del código del connector), con la que el diagnóstico avisa qué sitios tienen el
 *   plugin viejo (F15, `bundledVersion`).
 */
final class PluginRelease
{
    public const ZIP = 'downloads/imagina-growth-connector.zip';

    private const MAIN_FILE = 'imagina-growth-connector.php';

    public static function bundledVersion(?string $zip = null, ?string $source = null): ?string
    {
        $zip ??= public_path(self::ZIP);
        if (is_file($zip) && class_exists(ZipArchive::class)) {
            $archive = new ZipArchive;
            if ($archive->open($zip) === true) {
                try {
                    for ($i = 0; $i < $archive->numFiles; $i++) {
                        $name = (string) $archive->getNameIndex($i);
                        if (basename($name) === self::MAIN_FILE && substr_count(trim($name, '/'), '/') <= 1) {
                            $version = self::parse((string) $archive->getFromIndex($i));
                            if ($version !== null) {
                                return $version;
                            }
                        }
                    }
                } finally {
                    $archive->close();
                }
            }
        }
        $source ??= base_path('../connector/'.self::MAIN_FILE);

        return is_file($source) ? self::parse((string) file_get_contents($source, length: 8192)) : null;
    }

    /** La cabecera «Version: X.Y.Z» del archivo principal de un plugin de WordPress. */
    public static function parse(string $header): ?string
    {
        return preg_match('/^[ \t\/*#@]*Version:\s*([0-9]+\.[0-9]+\.[0-9]+[0-9A-Za-z.\-]*)/mi', $header, $m) === 1 ? $m[1] : null;
    }

    /** El plugin que trae el paquete del chat de la web (`igr-w-chat.js`, docs/diseno/chat-web.md §3.5). */
    public const WEB_CHAT_MIN = '0.1.6';

    /**
     * El plugin con el chat rediseñado (0.26.0, chat-web.md §7). Con el 0.1.6 o el 0.1.7 el sitio sigue mostrando el chat
     * de antes (sin tema, preguntas sugeridas, tarjetas ni calificación); el hub le manda el texto como siempre.
     */
    public const WEB_CHAT_REDESIGN = '0.1.8';

    /**
     * El plugin con los widgets de la tienda de la 0.26.1: el disparador «al hacer clic en un elemento» (y el botón
     * flotante del quiz de fábrica, que no trae selector), la barra de arriba que no tapa el encabezado del sitio y es de
     * una línea en el celular, y el color de la marca en el teaser, la ruleta y el banner. Con uno anterior los widgets
     * salen como antes y el editor lo avisa.
     */
    public const STORE_WIDGETS = '0.1.9';

    /**
     * El plugin con la web de la 0.30.0 (revisión de módulos W1–W6, W9): los widgets y los espacios de la tienda con la
     * marca, el popup que convierte (y «Recíbelo por WhatsApp»), el botón de WhatsApp con contexto, las recomendaciones y
     * los banners medidos y el programa de puntos visible. Con uno anterior el sitio sigue como antes y el editor lo avisa.
     */
    public const STORE_WIDGETS_V2 = '0.1.10';

    /**
     * El plugin con `order.mark_paid` (0.32.0, revisión de módulos C4): «Confirmar pago» desde el chat da por pagado un
     * pedido en espera o pendiente. Con uno anterior el botón lo dice («Actualiza el plugin a la 0.1.11…») en lugar de
     * fallar.
     */
    public const CHAT_PAYMENTS = '0.1.11';

    /**
     * El plugin con el chat de la web que muestra las fotos y los PDF que manda el negocio (0.32.0, revisión de módulos
     * C9): pide `v=3` y pinta `media`. Con uno anterior el chat recibe el enlace en el texto y el editor lo avisa.
     */
    public const WEB_CHAT_MEDIA = '0.1.11';

    /**
     * El plugin de la tienda de la 0.34.0 (revisión de módulos W7, W8, W10–W12): las tarjetas con «Agregar al carrito» y
     * «Llévalos juntos», las recomendaciones solas en la ficha y en el carrito, la invitación a referir en la página de
     * gracias, las reseñas con resumen y filtros y el quiz con avance e imágenes. Con uno anterior el sitio sigue como
     * antes y el panel lo avisa.
     */
    public const STORE_WIDGETS_V3 = '0.1.12';

    /**
     * El plugin con los ajustes finos del diseño de los widgets (0.59.0, modulos.md M12): ancho del cuadro, qué tanto se
     * oscurece la página detrás, la letra y el título centrado (`--w`, `--wi`, `--ov`, `--ff` y `--ta` en
     * `tracker/widgets/lib/forms.ts`). Con uno anterior el widget sale con el tamaño, el fondo y la letra de siempre.
     */
    public const WIDGET_LOOK = '0.1.21';

    /**
     * El plugin con «Llamar por WhatsApp» (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): el botón flotante de WhatsApp
     * pinta el enlace `wa.me/call/…` y el chat de la web lo pone en su menú, cuando `widgets.json` lo trae (el número
     * tiene las llamadas activas y la opción está encendida). Con uno anterior el sitio sigue como antes.
     */
    public const WA_CALLS = '0.1.13';

    /**
     * El plugin con `privacy.erase_local` (0.45.0, cumplimiento.md §9): al borrar a una persona, el sitio borra los eventos
     * del outbox que la mencionan y su nivel VIP (`Privacy\Jobs\EraseSiteLocalData`). A un sitio con uno anterior no se le
     * manda (no lo entiende): un evento suyo que aún no salió puede volver a crear el contacto, que sigue suprimido para
     * los mensajes por el índice ciego de `suppressions`.
     */
    public const ERASE_LOCAL = '0.1.15';

    /**
     * Pedidos desde el chat (hub 0.48.0, competencia-funciones-2026-12.md): `order.prepay_offer`, `order.prepay_revert`,
     * `order.cancel` y `order.update_address` (api-connector.md §6), siempre después de que el cliente lo confirma en el
     * chat, y los eventos `subscription.*` de WooCommerce Subscriptions. Con un plugin anterior la bandeja no los ofrece.
     */
    public const ORDER_ACTIONS = '0.1.16';

    /**
     * Envíos (hub 0.49.0): el evento `shipment.updated` con la guía y el estado que dejan los plugins de seguimiento de
     * la tienda (Shipment Tracking, Advanced Shipment Tracking, AfterShip y YITH) y el seguimiento en `order.lookup`. Con
     * un plugin anterior solo cuenta el estado del pedido.
     */
    public const SHIPMENTS = '0.1.17';

    /**
     * Conversión en la tienda (hub 0.55.0): el paquete `igr-w-store.js` (barra de envío gratis con progreso, «sale hoy»,
     * cuenta regresiva, botón de compra fijo, sugeridos al agregar al carrito y popularidad) y la cookie `_igr_add` con lo
     * que se acaba de agregar. Con un plugin anterior, `widgets.json` no publica esos widgets.
     */
    public const CONVERSION_WIDGETS = '0.1.18';

    /**
     * Preguntas y respuestas en la ficha (hub 0.56.0, modulos.md M15): el comando `product.qa.set` con la lista publicada
     * de un producto (api-connector.md §6). A un plugin anterior no se le manda; la pantalla pide actualizarlo.
     */
    public const PRODUCT_QA = '0.1.19';

    /**
     * Avisos del navegador a compradores (hub 0.57.0, modulos.md M07, api-connector.md §8.3): el service worker en
     * `/?igr_sw=1`, el paquete `igr-push.js` (la tarjeta del carrito y «Avísame en este navegador») y `ons.ps`. Con un
     * plugin anterior, `widgets.json` no trae `push` y la pantalla pide actualizarlo.
     */
    public const SHOPPER_PUSH = '0.1.20';

    /**
     * El chat de la web y el botón de WhatsApp a la medida (hub 0.59.0, docs/diseno/chat-web.md §8): el botón con otro
     * ícono o una imagen, tamaño, forma, colores, sombra, animación y burbuja de saludo con retraso; la ventana con su
     * ancho, alto, esquinas, fuente, cabecera y burbujas; el estado según el horario, los textos nuevos, cuándo aparece o se
     * abre solo y la posición en el celular (`LauncherStyle`). Con un plugin anterior el chat y el botón se ven como antes
     * (las llaves nuevas de `widgets.json` se ignoran) y el editor lo avisa.
     */
    public const WEB_CHAT_STYLE = '0.1.21';

    /**
     * El plugin que recibe el secreto nuevo de `secret.rotate` cifrado (`secret_box`) y no encadena dos rotaciones
     * (0.67.0, auditoría de seguridad G3). A uno anterior el hub le manda `secret` como siempre (solo por HTTPS).
     */
    public const SECRET_BOX = '0.1.23';

    /**
     * El plugin que cambia o quita una respuesta del dueño que ya está en la tienda (`review.reply` con `reply_id`, hub
     * 0.78.0). Uno anterior pondría la nueva debajo de la vieja: no se le manda y la reseña lo dice.
     */
    public const REVIEW_REPLY_EDIT = '0.1.27';

    /** El plugin que vuelve a leer sus ajustes cuando el hub le avisa (`config.refresh`, 0.75.0). */
    public const CONFIG_REFRESH = '0.1.25';

    /**
     * El plugin con el envío gratis de los niveles VIP y «Usar saldo» junto a otro cupón (hub 0.78.0, modulos.md M13): el
     * envío gratis de un nivel se da en el checkout a quien lo tenga. Con uno anterior el nivel solo lo dice.
     */
    public const VIP_SHIPPING = '0.1.27';

    /** El plugin que rechaza al pagar un cupón de primera compra a quien ya compró (hub 0.78.0). Uno anterior lo acepta. */
    public const FIRST_PURCHASE = '0.1.27';

    /**
     * El plugin con `shipping.quote` y el envío en `order.create_payment_link` (hub 0.80.0, api-connector.md §6): el enlace
     * de pago del chat cobra también lo que se envía. Con uno anterior la bandeja solo ofrece el carrito listo; nunca se le
     * manda `shipping`, porque lo ignoraría y el pedido saldría sin cobrar el envío.
     */
    public const SHIPPING_QUOTE = '0.1.28';

    /**
     * El plugin entiende la orden `outbox.retry` (0.84.0, S22): volver a enviar, desde el panel, los datos que no se pudieron
     * enviar. Con uno anterior se hace en WordPress («Volver a intentar los que fallaron»).
     */
    public const OUTBOX_RETRY = '0.1.30';

    /** El plugin que reconoce también Cookie Notice, GDPR Cookie Compliance, Borlabs, iubenda y WP Cookie Consent (0.84.0). */
    public const COOKIE_BANNERS = '0.1.30';

    /**
     * El plugin con la tarjeta para comprobar quién es en el chat de la web (hub 0.90.0, chat-web.md §10). Con uno anterior el
     * código también se pide, y la persona lo escribe en el mensaje.
     */
    public const WEB_CHAT_CHECK = '0.1.31';

    /**
     * El plugin con el enlace a las peticiones, quejas y reclamos al pie del chat de la web (hub 0.91.0, api-connector.md §8.4). Uno anterior no
     * lee `cases_url` y el chat sale como antes.
     */
    public const CASES_LINK = '0.1.32';

    /**
     * El plugin trae la página de ayuda y el formulario de peticiones, quejas y reclamos en un bloque, un shortcode y un widget de Elementor, el
     * botón «Tengo un problema con este pedido» y abre el chat con `#igr-chat` (0.91.0, api-connector.md §7.3).
     */
    public const HELP_PAGE = '0.1.32';

    /** ¿`$version` es más vieja que `$than`? Una versión desconocida (null) cuenta como vieja. */
    public static function older(?string $version, string $than): bool
    {
        return $version === null || $version === '' || version_compare($version, $than, '<');
    }

    /**
     * ¿A esta web le falta actualizar el plugin para eso? La que tiene la línea de código, nunca (0.95.0): lo suyo lo sirve el hub, siempre al día. Si
     * ahí se puede o no lo dice `SiteCapabilities`, y es otra pregunta: por eso con un sitio se usa esta y no `older`.
     */
    public static function behind(Site $site, string $than): bool
    {
        $version = $site->getAttribute('plugin_version');

        return $site->install !== SiteCapabilities::SCRIPT && self::older(is_string($version) ? $version : null, $than);
    }

    public static function minVersion(): string
    {
        return (string) config('igr.min_plugin_version');
    }

    public static function latestVersion(): string
    {
        return (string) config('igr.plugin.latest_version');
    }

    public static function downloadUrl(): string
    {
        return rtrim((string) config('igr.urls.app'), '/').(string) config('igr.plugin.download_path');
    }

    /**
     * `outdated`: el sitio usa una versión menor que la mínima (debe actualizar); `update_available`: hay una más nueva.
     *
     * @return array{min_version: string, latest_version: string, download_url: string, status: string}
     */
    public static function forSite(Site $site): array
    {
        $current = (string) $site->getAttribute('plugin_version');
        $status = 'current';
        if ($current !== '' && self::isVersion($current)) {
            if (version_compare($current, self::minVersion(), '<')) {
                $status = 'outdated';
            } elseif (version_compare($current, self::latestVersion(), '<')) {
                $status = 'update_available';
            }
        }

        return [
            'min_version' => self::minVersion(),
            'latest_version' => self::latestVersion(),
            'download_url' => self::downloadUrl(),
            'status' => $status,
        ];
    }

    private static function isVersion(string $v): bool
    {
        return preg_match('/^\d+\.\d+\.\d+$/', $v) === 1;
    }
}
