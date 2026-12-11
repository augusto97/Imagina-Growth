<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;

/**
 * **La** regla del contenido de una respuesta rápida (0.32.0, revisión de módulos C6, modulos.md M11).
 *
 * - **Datos del contacto en el texto** con las mismas variables y el mismo motor de las plantillas (Liquid en sandbox,
 *   `TemplateVariables::contact` y `::store`): `{{ contacto.nombre }}`, `{{ contacto.nombre | default: 'hola' }}`,
 *   `{{ tienda.direccion }}`… Solo las raíces `contacto` y `tienda` (`ROOTS`): nunca correo ni teléfono, y siempre del
 *   contacto del chat donde se usa, nunca de otro.
 * - **La ubicación del local** (`location`): `{lat, lng, name?, address?}` con la forma de `SharedContent::location`. Sale
 *   como ubicación solo si el proveedor la manda (`ChannelCapabilities::$location`); si no, como texto con el enlace de
 *   mapas (`locationText`).
 */
final class QuickReplyContent
{
    /** Las raíces de variables que entiende una respuesta rápida. */
    public const ROOTS = ['contacto', 'tienda'];

    /** Las variables que ofrece la pantalla (las de `TemplateVariables::contact` y `::store` útiles en un chat). */
    public const VARIABLES = [
        'contacto.nombre', 'contacto.apellido', 'contacto.nombre_completo', 'contacto.ciudad', 'contacto.pedidos',
        'contacto.puntos', 'contacto.nivel', 'tienda.nombre', 'tienda.url', 'tienda.direccion', 'tienda.whatsapp_url',
    ];

    public function __construct(
        private readonly LiquidSandbox $sandbox,
        private readonly TemplateVariables $variables,
    ) {}

    /**
     * El texto con los datos del contacto del chat (o sin contacto, con los datos vacíos).
     *
     * @throws InvalidArgumentException si el texto no se puede leer (una etiqueta o un filtro mal escrito)
     */
    public function render(Workspace $workspace, ?Contact $contact, string $body): string
    {
        try {
            return trim($this->sandbox->render($body, [
                'contacto' => TemplateVariables::contact($contact),
                'tienda' => TemplateVariables::store($workspace),
            ], $this->variables->register($workspace), __('la respuesta rápida')));
        } catch (TemplateRenderException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Las variables del texto que no existen en una respuesta rápida (`{{ cliente.nombre }}`, `{{ carrito.url }}`).
     *
     * @return list<string>
     */
    public static function unknown(string $body): array
    {
        preg_match_all('/\{\{-?\s*([a-zA-Z_][a-zA-Z0-9_]*)((?:\.[a-zA-Z0-9_]+)*)/u', $body, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $match) {
            if (! in_array($match[1], self::ROOTS, true)) {
                $out[] = $match[1].$match[2];
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * La ubicación normalizada (o null si no es una ubicación válida).
     *
     * @return array{lat: float, lng: float, name?: string, address?: string}|null
     */
    public static function location(mixed $raw): ?array
    {
        return SharedContent::location($raw);
    }

    /** El enlace de mapas de una ubicación (el mismo que arma `mapsUrl` en la bandeja). */
    public static function mapsUrl(float $lat, float $lng): string
    {
        return 'https://www.google.com/maps/search/?api=1&query='.$lat.','.$lng;
    }

    /**
     * La ubicación como texto, para el proveedor que no manda ubicaciones: «📍 Nombre», la dirección y el enlace de mapas.
     *
     * @param  array{lat: float, lng: float, name?: string, address?: string}  $place
     */
    public static function locationText(array $place): string
    {
        $lines = array_filter([
            isset($place['name']) ? '📍 '.$place['name'] : null,
            $place['address'] ?? null,
            self::mapsUrl($place['lat'], $place['lng']),
        ], fn ($v) => is_string($v) && $v !== '');
        if (! isset($place['name'])) {
            $lines = ['📍 '.implode("\n", $lines)];
        }

        return implode("\n", $lines);
    }
}
