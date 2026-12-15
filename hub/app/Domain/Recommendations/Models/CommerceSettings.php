<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Models;

use App\Domain\Commerce\Contracts\RecommendationService;
use App\Support\Tenancy\BelongsToWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Ajustes de comercio en el sitio de un espacio de trabajo (una fila por espacio):
 *
 * - `recommendations`: `{enabled: bool, kinds: {para_ti: bool, …}, auto: {product: bool, cart: bool}}`. `auto` (0.34.0,
 *   W8): el plugin 0.1.12 pinta solo «Se compran juntos» con «Llévalos juntos» en la ficha y «Completa tu compra» en
 *   el carrito, sin shortcodes; apagado hasta que el comerciante lo enciende.
 * - `watches`: `{enabled: bool, channels: ["whatsapp","email","sms","push"], templates: {back_in_stock: {whatsapp: "tpl_…",
 *   push: {title, body}}, price_drop: {…}}, push_set: bool}`.
 *   Sin plantilla elegida, el correo y el SMS usan las de la biblioteca (M08);
 *   WhatsApp necesita una plantilla aprobada elegida en el panel. El push del navegador (0.57.0) no usa plantillas: lleva
 *   su título y su texto (Liquid con `producto`) por tipo. Mientras nadie guardó los canales después de la 0.57.0
 *   (`push_set` ausente), `push` va encendido: solo se usa si `ShopperPush::enabledFor` el sitio y con una suscripción.
 *
 * @property string $workspace_id
 * @property array<string, mixed>|null $recommendations
 * @property array<string, mixed>|null $watches
 */
class CommerceSettings extends Model
{
    use BelongsToWorkspace;

    protected $table = 'commerce_settings';

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['workspace_id', 'recommendations', 'watches'];

    protected function casts(): array
    {
        return ['recommendations' => 'array', 'watches' => 'array'];
    }

    /** Los ajustes del espacio de trabajo activo (sin guardar si no existen). */
    public static function current(): self
    {
        $id = app(CurrentWorkspace::class)->id();

        return self::query()->find($id) ?? new self(['workspace_id' => $id]);
    }

    /** @return array{enabled: bool, kinds: array<string, bool>, auto: array{product: bool, cart: bool}} */
    public function recommendationSettings(): array
    {
        $raw = $this->recommendations ?? [];
        $kinds = [];
        foreach (RecommendationService::KINDS as $kind) {
            $kinds[$kind] = (bool) ($raw['kinds'][$kind] ?? true);
        }

        return [
            'enabled' => (bool) ($raw['enabled'] ?? true),
            'kinds' => $kinds,
            'auto' => ['product' => (bool) ($raw['auto']['product'] ?? false), 'cart' => (bool) ($raw['auto']['cart'] ?? false)],
        ];
    }

    /**
     * Lo que el plugin pinta solo (`onsite` de `/v1/s/config`): el interruptor, las recomendaciones encendidas y el
     * tipo que usa cada lugar.
     *
     * @return array{reco_product: bool, reco_cart: bool}
     */
    public function autoRecommendations(): array
    {
        $s = $this->recommendationSettings();

        return [
            'reco_product' => $s['enabled'] && $s['auto']['product'] && $s['kinds']['bought_together'],
            'reco_cart' => $s['enabled'] && $s['auto']['cart'] && $s['kinds']['complete_cart'],
        ];
    }

    /** Los canales del «avísame», en el orden en que se prueban. */
    public const WATCH_CHANNELS = ['whatsapp', 'email', 'sms', 'push'];

    /** Los canales con plantilla (el push lleva su título y su texto). */
    public const WATCH_TEMPLATE_CHANNELS = ['email', 'whatsapp', 'sms'];

    /** Topes del título y el texto de un push del «avísame» (los del aviso: `PushPayload`). */
    public const PUSH_TITLE_MAX = 60;

    public const PUSH_BODY_MAX = 140;

    /**
     * @return array{enabled: bool, channels: list<string>, templates: array<string, array{email: string|null, whatsapp: string|null, sms: string|null, push: array{title: string, body: string}}>}
     */
    public function watchSettings(): array
    {
        $raw = $this->watches ?? [];
        $stored = (array) ($raw['channels'] ?? self::WATCH_CHANNELS);
        if (($raw['push_set'] ?? false) !== true && ! in_array('push', $stored, true)) {
            $stored[] = 'push';
        }
        $channels = array_values(array_intersect(self::WATCH_CHANNELS, $stored));
        $templates = [];
        foreach (ProductWatch::KINDS as $kind) {
            $row = [];
            foreach (self::WATCH_TEMPLATE_CHANNELS as $channel) {
                $value = $raw['templates'][$kind][$channel] ?? null;
                $row[$channel] = is_string($value) && $value !== '' ? $value : null;
            }
            $row['push'] = self::pushTexts($kind, $raw['templates'][$kind]['push'] ?? null);
            $templates[$kind] = $row;
        }

        return ['enabled' => (bool) ($raw['enabled'] ?? true), 'channels' => $channels, 'templates' => $templates];
    }

    /**
     * El título y el texto del push de un tipo de aviso: lo guardado o los de fábrica.
     *
     * @return array{title: string, body: string}
     */
    public static function pushTexts(string $kind, mixed $stored): array
    {
        $defaults = $kind === 'price_drop'
            ? ['title' => __('Bajó de precio: {{ producto.nombre }}'), 'body' => __('Ahora cuesta {{ producto.precio | moneda }}.')]
            : ['title' => __('Volvió: {{ producto.nombre }}'), 'body' => __('Ya puedes comprarlo otra vez.')];
        $stored = is_array($stored) ? $stored : [];
        $out = [];
        foreach (['title' => self::PUSH_TITLE_MAX, 'body' => self::PUSH_BODY_MAX] as $key => $max) {
            $value = is_string($stored[$key] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $stored[$key])) : '';
            $out[$key] = $value !== '' ? mb_substr($value, 0, $max) : $defaults[$key];
        }

        return ['title' => $out['title'], 'body' => $out['body']];
    }
}
