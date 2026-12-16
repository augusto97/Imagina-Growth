<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Preview;

use App\Domain\Onsite\Actions\ResolveQuizOutcome;
use App\Domain\Onsite\Actions\SubmitWidget;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use Illuminate\Support\Str;

/**
 * Vista previa fiel de un widget (W1, 0.30.0): el borrador sin guardar pintado por el mismo paquete del navegador que
 * corre en la tienda (`igr-widgets.js` e `igr-w-*.js`, WidgetBundles), dentro de una página de ejemplo que el editor pone
 * en un `iframe` con `sandbox="allow-scripts allow-forms"` (origen opaco, sin la sesión del panel).
 *
 * Lo publicado sale de `PublicWidgetConfig::entry` (la misma forma de `widgets.json`), con la variante elegida y reglas
 * neutras: se muestra en el momento, en cualquier página y dispositivo, sin frecuencia. Nada sale de la página: la CSP no
 * deja conectar a ningún lado y un guion propio reemplaza `fetch` (`visitor.json` y el envío responden con datos de
 * ejemplo: el mensaje final, un cupón de muestra, el premio de la ruleta según sus pesos y los productos del quiz según
 * sus reglas), `sendBeacon`, las cookies y el almacenamiento (en memoria). Los enlaces no navegan: un aviso dice a dónde
 * llevarían (WhatsApp, con su mensaje).
 */
final class WidgetPreview
{
    /** Código de referido de ejemplo: la bienvenida de referido solo sale con uno (staticMatch). */
    public const SAMPLE_REFERRAL = 'ANA123';

    /** El número de ejemplo del botón de WhatsApp que todavía no tiene el suyo (0.59.0): solo para pintarlo. */
    public const SAMPLE_WA_NUMBER = '573000000000';

    /** Lo que tarda el envío de ejemplo: se alcanza a ver el «enviando». */
    public const SUBMIT_DELAY_MS = 450;

    /** La página de ejemplo: la ficha de un producto (tienda) o la de un servicio (sin carrito ni precio, 0.61.0). */
    public const PAGE_PRODUCT = 'product';

    public const PAGE_SERVICE = 'service';

    public function __construct(private readonly PublicWidgetConfig $config, private readonly ResolveQuizOutcome $quiz) {}

    /**
     * @param  array<string, mixed>  $attributes  el borrador ya validado por WidgetValidator (sin guardar)
     */
    public function html(Workspace $workspace, OnsiteWidget $saved, array $attributes, int $variant = 0, string $page = self::PAGE_PRODUCT): string
    {
        $widget = $this->draft($saved, $attributes, $variant);
        $site = $this->site($widget);
        $service = $page === self::PAGE_SERVICE;
        $product = $service ? $this->sampleService($site) : $this->sampleProduct($workspace, $site);
        $entry = $this->config->entry($workspace, $widget);
        if ($widget->kind === 'wa_widget') {
            // El botón de WhatsApp sin número todavía (uno nuevo) no se pintaba: en la vista previa va con uno de ejemplo
            // (el clic no abre nada, lo explica `labels.waEmpty`), y aparece enseguida aunque se pida esperar (0.59.0).
            if (strlen((string) ($entry['wa']['number'] ?? '')) < 8) {
                $entry['wa']['number'] = self::SAMPLE_WA_NUMBER;
            }
            unset($entry['design']['appear']);
            foreach ($entry['variants'] as $i => $v) {
                unset($entry['variants'][$i]['design']['appear']);
            }
        }
        $nonce = Str::random(24);
        $brand = BrandKit::color($workspace);

        $data = [
            'config' => [
                // Un dominio que no existe: aunque algo se saltara el reemplazo de `fetch`, no llega a ningún lado.
                'widgetsUrl' => 'https://preview.invalid/p/preview/widgets.json',
                'widgetsJs' => WidgetBundles::runtimeUrl(),
                'currency' => $workspace->currency ?: 'COP',
                'siteId' => null,
                'waRef' => ['enabled' => false, 'widgets' => false],
            ],
            'page' => $service ? ['type' => 'other'] : ['type' => 'product', 'product' => ['id' => 'preview', 'name' => $product['name']]],
            'widgets' => ['widgets' => [$entry], 'consents' => $this->config->legalConsents($workspace)],
            'cookie' => '_igr_src='.rawurlencode((string) json_encode(['l' => ['referral_code' => self::SAMPLE_REFERRAL]])),
            'productUrl' => $product['url'],
            'sample' => $this->sample($workspace, $widget, $site),
            'labels' => [
                'wa' => __('En tu web, esto abre WhatsApp con el mensaje: «:text»'),
                'waEmpty' => __('En tu web, esto abre WhatsApp.'),
                'link' => __('En tu web, este enlace lleva a :host.'),
            ],
        ];

        return view('onsite.preview', [
            'workspace' => $workspace,
            'widget' => $widget,
            'slot' => $widget->slot(),
            'widgetId' => $entry['id'],
            'product' => $product,
            'service' => $service,
            'brand' => $brand,
            'brandText' => $brand !== null ? BrandKit::textOn($brand) : null,
            'logo' => preg_match('#^https?://#i', BrandKit::logoUrl($workspace)) === 1 ? BrandKit::logoUrl($workspace) : null,
            'nonce' => $nonce,
            'csp' => $this->csp($nonce),
            'runtime' => WidgetBundles::runtimeUrl(),
            'data' => $data,
        ])->render();
    }

    /**
     * La miniatura real de una plantilla de la galería (0.34.0, W11): el widget que crearía «Usar» (los mismos valores de
     * `CreateWidget::build`, con el color del kit de marca) sin guardarlo, pintado igual que el editor.
     *
     * @param  array{targeting: array<string, mixed>, design: array<string, mixed>, content: array<string, mixed>, variants: list<array<string, mixed>>, consent_config: array<string, mixed>, coupon_config: array<string, mixed>, quiz: array<string, mixed>|null}  $built
     */
    public function template(Workspace $workspace, string $kind, string $name, array $built, string $page = self::PAGE_PRODUCT): string
    {
        $quiz = $built['quiz'];
        unset($built['quiz']);
        $widget = (new OnsiteWidget)->forceFill(['id' => (string) Str::ulid(), 'workspace_id' => $workspace->id, 'site_id' => null, 'name' => $name, 'kind' => $kind] + $built);
        if ($kind === 'quiz') {
            $widget->setRelation('quiz', is_array($quiz) ? (new Quiz)->forceFill($quiz) : null);
        }

        return $this->html($workspace, $widget, [], 0, $page);
    }

    /**
     * El borrador como un widget sin guardar: la variante elegida, reglas neutras y el quiz del borrador.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function draft(OnsiteWidget $saved, array $attributes, int $variant): OnsiteWidget
    {
        $quiz = $attributes['quiz'] ?? null;
        unset($attributes['quiz'], $attributes['starts_at'], $attributes['ends_at'], $attributes['name'], $attributes['priority']);
        $widget = clone $saved;
        $widget->forceFill($attributes);
        $variants = WidgetSchema::variants($widget);
        $chosen = $variants[$variant] ?? $variants[0];
        $widget->forceFill([
            'variants' => [['key' => $chosen['key'], 'weight' => 100, 'design' => $chosen['design'], 'content' => $chosen['content']]],
            'design' => $chosen['design'],
            'content' => $chosen['content'],
            'targeting' => self::neutralTargeting(),
        ]);
        if ($widget->kind === 'quiz') {
            $widget->setRelation('quiz', is_array($quiz) ? (new Quiz)->forceFill($quiz) : $saved->quiz);
        }

        return $widget;
    }

    /**
     * Sin reglas: en el momento, en cualquier página y dispositivo, sin frecuencia ni visitante.
     *
     * @return array<string, mixed>
     */
    public static function neutralTargeting(): array
    {
        return [
            'trigger' => ['type' => 'immediate', 'value' => null],
            'pages' => ['include' => [], 'exclude' => []],
            'page_types' => [],
            'devices' => [],
            'new_visitors' => null,
            'utm' => [],
            'referral' => false,
            'countries' => [],
            'segments' => [],
            'cart_value_min' => null,
            'hide_for_subscribers' => false,
            'frequency' => ['max_views' => 0, 'cooldown_days' => 0],
        ];
    }

    private function site(OnsiteWidget $widget): ?Site
    {
        $query = Site::query();

        return ($widget->site_id !== null ? $query->find($widget->site_id) : null) ?? Site::query()->orderBy('created_at')->first();
    }

    /**
     * El producto de la página de ejemplo: el más visto o vendido del catálogo; sin catálogo, uno de muestra.
     *
     * @return array{name: string, price: string, image: string|null, url: string}
     */
    private function sampleProduct(Workspace $workspace, ?Site $site): array
    {
        $card = $site !== null ? ($this->quiz->products($site, [], 1)[0] ?? null) : null;
        $currency = (string) ($card['currency'] ?? $workspace->currency ?: 'COP');
        $amount = $card !== null ? (float) $card['price'] : ($currency === 'USD' ? 39.0 : 159900.0);
        $url = is_string($card['url'] ?? null) && preg_match('#^https?://#i', (string) $card['url']) === 1
            ? (string) $card['url']
            : rtrim((string) ($site?->getAttribute('url') ?: 'https://tutienda.com'), '/').'/producto/camisa-de-lino-azul/';

        return [
            'name' => $card !== null && $card['name'] !== '' ? (string) $card['name'] : __('Camisa de lino azul'),
            'price' => ($currency === 'USD' ? 'US$' : '$').number_format($amount, $currency === 'USD' ? 2 : 0, ',', '.'),
            'image' => is_string($card['image'] ?? null) && str_starts_with((string) $card['image'], 'https://') ? (string) $card['image'] : null,
            'url' => $url,
        ];
    }

    /**
     * La página de ejemplo de un negocio de servicios (0.61.0): la portada de su web con un servicio destacado, sin
     * precio ni carrito, para que una clínica o un estudio no vean su formulario sobre la ficha de una camisa.
     *
     * @return array{name: string, price: string, image: string|null, url: string}
     */
    private function sampleService(?Site $site): array
    {
        return [
            'name' => __('Agenda tu valoración sin costo'),
            'price' => '',
            'image' => null,
            'url' => rtrim((string) ($site?->getAttribute('url') ?: 'https://tunegocio.com'), '/').'/servicios/',
        ];
    }

    /**
     * Lo que responde el envío de ejemplo (el guion de la página arma el resultado como SubmitWidget::message).
     *
     * @return array<string, mixed>
     */
    private function sample(Workspace $workspace, OnsiteWidget $widget, ?Site $site): array
    {
        $content = (array) (WidgetSchema::variants($widget)[0]['content'] ?? []);
        $config = (array) ($widget->coupon_config ?? []);
        $sample = [
            'kind' => $widget->kind,
            'delay' => self::SUBMIT_DELAY_MS,
            'success' => (string) ($content['success'] ?? ''),
            'lose' => (string) ($content['lose'] ?? ''),
            'loseDefault' => __('¡Gracias por participar!'),
            'thanks' => __('¡Gracias! Ya quedaste registrado.'),
            'coupon' => null,
            'prizes' => [],
            'quiz' => null,
        ];
        if ($widget->kind === 'spin_wheel') {
            foreach ((array) ($config['prizes'] ?? []) as $prize) {
                if (is_array($prize) && is_string($prize['key'] ?? null)) {
                    $sample['prizes'][] = [
                        'key' => $prize['key'],
                        'label' => (string) ($prize['label'] ?? ''),
                        'weight' => max(0, (int) ($prize['weight'] ?? 0)),
                        'coupon' => is_array($prize['coupon'] ?? null) ? $this->coupon($workspace, $prize['coupon']) : null,
                    ];
                }
            }
        } elseif (WidgetSchema::givesCoupon($widget)) {
            $sample['coupon'] = $this->coupon($workspace, $config);
        }
        if ($widget->kind === 'quiz' && $widget->quiz !== null) {
            $sample['quiz'] = $this->quizSample($widget->quiz, $site);
        }

        return $sample;
    }

    /**
     * Las reglas del quiz con sus productos ya buscados: el guion elige la primera que cumple las respuestas.
     *
     * @return array{rules: list<array{match: array<mixed>, message: string, products: list<array<string, mixed>>}>, fallback: array{message: string, products: list<array<string, mixed>>}}
     */
    private function quizSample(Quiz $quiz, ?Site $site): array
    {
        $outcomes = (array) ($quiz->outcomes ?? []);
        $limit = max(1, min(12, (int) ($outcomes['limit'] ?? 4)));
        $products = fn (array $rule) => $site !== null ? $this->quiz->products($site, $rule, $limit) : [];
        $rules = [];
        foreach (array_slice((array) ($outcomes['rules'] ?? []), 0, 12) as $rule) {
            if (is_array($rule)) {
                $rules[] = ['match' => (array) ($rule['match'] ?? []), 'message' => (string) ($rule['message'] ?? ''), 'products' => $products((array) ($rule['products'] ?? []))];
            }
        }
        $fallback = (array) ($outcomes['fallback'] ?? []);

        return ['rules' => $rules, 'fallback' => ['message' => (string) ($fallback['message'] ?? ''), 'products' => $products((array) ($fallback['products'] ?? ['kind' => 'trending']))]];
    }

    /**
     * Un cupón de muestra con el prefijo, el descuento y el vencimiento que tendría el de verdad.
     *
     * @param  array<string, mixed>  $spec
     * @return array{code: string, description: string, expires_at: string}
     */
    private function coupon(Workspace $workspace, array $spec): array
    {
        $prefix = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($spec['prefix'] ?? '')));

        return [
            'code' => ($prefix !== '' ? $prefix : 'CUPON').'-7K2Q9',
            'description' => SubmitWidget::describe((string) ($spec['kind'] ?? 'percent'), (string) ($spec['amount'] ?? '0'), $workspace->currency ?: 'COP', $spec['minimum_amount'] ?? null),
            'expires_at' => now($workspace->timezone ?: 'America/Bogota')->addDays(max(1, (int) ($spec['expires_in_days'] ?? 7)))->toDateString(),
        ];
    }

    /**
     * Solo los paquetes del hub y el guion con su nonce; ninguna conexión, formulario ni base. Las imágenes https (las del
     * catálogo) y las del hub (el logo).
     */
    private function csp(string $nonce): string
    {
        $hub = rtrim(url('/'), '/');

        return "default-src 'none'; script-src 'nonce-{$nonce}' {$hub}; style-src 'unsafe-inline'; img-src https: data: {$hub}; font-src https: data:; connect-src 'none'; form-action 'none'; base-uri 'none'";
    }
}
