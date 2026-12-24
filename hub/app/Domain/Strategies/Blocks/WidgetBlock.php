<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Blocks;

use App\Domain\Flows\Library\LibraryDiscount;
use App\Domain\Onsite\Actions\ChangeWidgetStatus;
use App\Domain\Onsite\Actions\CreateWidget;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Strategies\Support\Previews;
use App\Domain\Strategies\Support\Requirements;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyDiscount;
use App\Domain\Strategies\Support\StrategyNotReady;
use Illuminate\Validation\ValidationException;

/**
 * Un widget de En el sitio (modulos.md M12) creado desde los valores por defecto de su tipo (CreateWidget) y activado
 * con ChangeWidgetStatus. Cuenta cualquier widget de los tipos de la estrategia (también los que creó la persona a
 * mano): si ya hay uno activo, la estrategia está activa; si hay uno en pausa, activar lo reanuda. Si no, usa el borrador
 * que ya esté listo (el que copió la agencia, 0.31.0 A3; sin sitio, toma el de la tienda) antes de crear uno nuevo.
 */
final class WidgetBlock implements GivesDiscount, StrategyBlock
{
    /** @param list<string> $kinds tipos que cuentan; el primero es el que se crea */
    public function __construct(public readonly array $kinds) {}

    public function kind(): string
    {
        return 'widget';
    }

    public function requirements(StrategyContext $ctx, array $options = []): array
    {
        return [];
    }

    public function state(StrategyContext $ctx): BlockState
    {
        $widgets = $ctx->widgets()->whereIn('kind', $this->kinds)->values();
        $refs = ['widgets' => array_values($widgets->pluck('id')->map(fn ($id) => (string) $id)->all())];
        $active = $widgets->firstWhere('status', 'active');
        if ($active !== null) {
            $siteDown = $active->site_id !== null && ! $ctx->connectedSites()->contains('id', $active->site_id);

            return BlockState::on('en-el-sitio?widget=wg_'.$active->id, $siteDown || ! $ctx->hasSite() ? ['site_down'] : [], $refs);
        }
        $paused = $widgets->firstWhere('status', 'paused');

        return $paused !== null ? BlockState::paused('en-el-sitio?widget=wg_'.$paused->id, $refs) : BlockState::off('en-el-sitio', $refs);
    }

    public function activate(StrategyContext $ctx, array $options, ?string $userId): array
    {
        $widgets = $ctx->widgets()->whereIn('kind', $this->kinds)->values();
        $active = $widgets->firstWhere('status', 'active');
        if ($active !== null) {
            return ['widgets' => [(string) $active->id]];
        }
        $existing = $widgets->firstWhere('status', 'paused') ?? $widgets->firstWhere('status', 'draft');
        $widget = $existing !== null
            ? OnsiteWidget::query()->findOrFail((string) $existing->id)
            : $this->create($ctx, $options, $userId);
        if ($widget->status === 'draft') {
            $this->completeDraft($widget, $ctx, $options);
        }
        try {
            app(ChangeWidgetStatus::class)->handle($widget, 'active');
        } catch (ValidationException $e) {
            throw new StrategyNotReady(__('strategies.errors.widget_pending'), [], array_map(fn ($m) => array_values(array_map('strval', (array) $m)), $e->errors()), 'en-el-sitio?widget='.$widget->publicId());
        }

        return ['widgets' => [$widget->id]];
    }

    /** @param  array<string, mixed>  $options */
    private function create(StrategyContext $ctx, array $options, ?string $userId): OnsiteWidget
    {
        $overrides = $this->overrides($ctx, $options);
        $name = $this->kinds[0].(($overrides['coupon_config']['enabled'] ?? true) ? '' : '_plain');

        return app(CreateWidget::class)->handle(__('strategies.widgets.'.$name), $this->kinds[0], $ctx->siteId(true), $userId, $overrides);
    }

    public function pause(StrategyContext $ctx, ?string $userId): array
    {
        foreach ($ctx->widgets()->whereIn('kind', $this->kinds)->where('status', 'active') as $row) {
            app(ChangeWidgetStatus::class)->handle(OnsiteWidget::query()->findOrFail((string) $row->id), 'paused');
        }

        return [];
    }

    public function preview(StrategyContext $ctx): array
    {
        return $this->show($ctx, []);
    }

    public function previewWith(StrategyContext $ctx, int $percent): array
    {
        return $this->show($ctx, ['discount' => $percent]);
    }

    /** El cupón de la ventana que ya existe (se cambia allí) o el que va a dar la nueva; solo la bienvenida de una tienda da uno. */
    public function discount(StrategyContext $ctx): ?array
    {
        $widget = $this->existing($ctx);
        if ($widget !== null) {
            $to = 'en-el-sitio?widget='.$widget->publicId();

            return match (true) {
                ! WidgetSchema::givesCoupon($widget) => null,
                // La que trajo la agencia llega sin valor (0.94.0): se propone el de siempre y se elige al prenderla.
                self::isBlank($widget) => StrategyDiscount::recommended((int) WidgetSchema::defaults('popup')['coupon_config']['amount'], max(1, (int) ($widget->coupon_config['expires_in_days'] ?? 7)), $widget->kind === 'popup'),
                // Cada premio de la ruleta tiene el suyo.
                $widget->kind === 'spin_wheel' => ['percent' => null, 'label' => __('strategies.discount.prizes'), 'expires_in_days' => 0, 'removable' => false, 'editable' => false, 'to' => $to],
                default => StrategyDiscount::existing((array) $widget->coupon_config, $ctx, $to),
            };
        }
        if ($this->kinds[0] !== 'popup' || ! $ctx->canGiveCoupons()) {
            return null;
        }
        $coupon = WidgetSchema::defaults('popup')['coupon_config'];

        return StrategyDiscount::recommended((int) $coupon['amount'], (int) $coupon['expires_in_days'], true);
    }

    /**
     * El cupón que da la ventana, para que la bienvenida que la acompaña dé el mismo (`FlowBlock`); `null` si no da uno solo.
     *
     * @return array<string, mixed>|null
     */
    public function coupon(StrategyContext $ctx): ?array
    {
        $widget = $this->existing($ctx);

        return $widget !== null && $widget->kind !== 'spin_wheel' && WidgetSchema::givesCoupon($widget) ? (array) $widget->coupon_config : null;
    }

    /** La que está funcionando, en pausa o en borrador, con sus textos y su regalo; null si todavía no hay ninguna. */
    private function existing(StrategyContext $ctx): ?OnsiteWidget
    {
        $widgets = $ctx->widgets()->whereIn('kind', $this->kinds)->values();
        $row = $widgets->firstWhere('status', 'active') ?? $widgets->firstWhere('status', 'paused') ?? $widgets->firstWhere('status', 'draft');

        return $row === null ? null : $ctx->remember('widget:'.$row->id, fn () => OnsiteWidget::query()->find((string) $row->id));
    }

    /**
     * La que ya existe se ve como está; la nueva, con los valores recomendados y el descuento que se elija.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function show(StrategyContext $ctx, array $options): array
    {
        $widget = $this->existing($ctx);
        if ($widget !== null) {
            if (self::isBlank($widget)) {
                $this->fillCoupon($widget = clone $widget, (int) ($options['discount'] ?? WidgetSchema::defaults('popup')['coupon_config']['amount']), $ctx);
            }

            return Previews::widget($widget->kind, (array) $widget->content);
        }

        return Previews::widget($this->kinds[0], array_replace(WidgetSchema::defaults($this->kinds[0])['content'], $this->overrides($ctx, $options)['content'] ?? []));
    }

    /**
     * Un borrador que llegó sin sitio ni número (copiado de otro cliente): el sitio de la tienda y el WhatsApp del negocio.
     *
     * @param  array<string, mixed>  $options
     */
    private function completeDraft(OnsiteWidget $widget, StrategyContext $ctx, array $options): void
    {
        if ($widget->site_id === null && $ctx->siteId(true) !== null) {
            $widget->site_id = $ctx->siteId(true);
        }
        $content = (array) $widget->content;
        if ($widget->kind === 'wa_widget' && trim((string) ($content['wa']['number'] ?? '')) === '') {
            $content['wa'] = ['number' => Requirements::waNumber($ctx, $options) ?? ''] + (array) ($content['wa'] ?? []);
            $widget->content = $content;
        }
        if (self::isBlank($widget)) {
            $this->fillCoupon($widget, (int) ($options['discount'] ?? WidgetSchema::defaults('popup')['coupon_config']['amount']), $ctx);
        }
        if ($widget->isDirty()) {
            $widget->save();
        }
    }

    /** ¿Da un porcentaje y nadie ha dicho cuánto? */
    private static function isBlank(OnsiteWidget $widget): bool
    {
        return $widget->status === 'draft' && $widget->kind !== 'spin_wheel' && WidgetSchema::givesCoupon($widget)
            && ($widget->coupon_config['kind'] ?? 'percent') === 'percent' && LibraryDiscount::isBlank((array) $widget->coupon_config);
    }

    /** El descuento que se eligió al prenderla, en el cupón y en los textos que lo prometen; con 0, la ventana que no regala nada. */
    private function fillCoupon(OnsiteWidget $widget, int $percent, StrategyContext $ctx): void
    {
        $fill = function (mixed $v) use (&$fill, $percent): mixed {
            return is_array($v) ? array_map($fill, $v) : (is_string($v) ? str_replace('[descuento]', $percent.' %', $v) : $v);
        };
        $plain = $percent > 0 ? [] : self::texts($ctx->canGiveCoupons() ? 'popup_plain' : 'popup_services', $ctx->hasChannel('whatsapp') || ! $ctx->hasChannel('email') ? 'body' : 'email_body');
        $widget->coupon_config = ['enabled' => $percent > 0] + ($percent > 0 ? ['amount' => (string) $percent] : []) + (array) $widget->coupon_config;
        $widget->content = $plain + $fill((array) $widget->content);
        if ($widget->variants !== null) {
            $widget->variants = array_map(fn (mixed $v): mixed => is_array($v) && is_array($v['content'] ?? null) ? ['content' => $plain + $fill($v['content'])] + $v : $v, (array) $widget->variants);
        }
    }

    /**
     * Valores recomendados según lo que el negocio tiene conectado: el popup pide el WhatsApp si hay un número
     * conectado (si no, el correo) y solo regala cupón con una tienda (el cupón lo crea WooCommerce), con el descuento que
     * se eligió al prenderla (`discount`; 0, ninguno: la ventana invita a recibir novedades). El botón de WhatsApp usa el
     * número de la cuenta conectada o el que llega en la activación.
     *
     * @param  array<string, mixed>  $options
     * @return array{content?: array<string, mixed>, consent_config?: array<string, mixed>, coupon_config?: array<string, mixed>}
     */
    private function overrides(StrategyContext $ctx, array $options): array
    {
        $kind = $this->kinds[0];
        $defaults = WidgetSchema::defaults($kind);
        $out = [];
        if ($kind === 'popup') {
            $store = $ctx->canGiveCoupons();
            $recommended = (int) $defaults['coupon_config']['amount'];
            $percent = $store ? (int) ($options['discount'] ?? $recommended) : 0;
            $byWhatsapp = $ctx->hasChannel('whatsapp') || ! $ctx->hasChannel('email');
            $name = ['key' => 'first_name', 'type' => 'text', 'required' => false, 'label' => __('Tu nombre')];
            $field = $byWhatsapp ? ['key' => 'phone', 'type' => 'tel', 'required' => true, 'label' => __('Tu WhatsApp')] : ['key' => 'email', 'type' => 'email', 'required' => true, 'label' => __('Tu correo')];
            $by = $byWhatsapp ? 'body' : 'email_body';
            $out['content'] = ['fields' => [$name, $field]] + match (true) {
                ! $store => self::texts('popup_services', $by),
                $percent === 0 => self::texts('popup_plain', $by),
                default => ($percent === $recommended ? [] : ['title' => __('strategies.widgets.popup_title', ['percent' => $percent])])
                    + ($byWhatsapp ? [] : ['body' => __('strategies.widgets.popup_email_body')]),
            };
            $out['consent_config'] = ['channels' => [$byWhatsapp ? 'whatsapp' : 'email']];
            $out['coupon_config'] = ['enabled' => $percent > 0] + ($percent > 0 ? ['amount' => (string) $percent] : []);
        } elseif ($kind === 'wa_widget') {
            $number = Requirements::waNumber($ctx, $options);
            $out['content'] = ['wa' => ['number' => $number ?? '', 'text' => (string) ($defaults['content']['wa']['text'] ?? '')]];
        }

        return $out;
    }

    /**
     * Los textos de una ventana que no regala un cupón.
     *
     * @return array{title: string, body: string, cta: string, success: string}
     */
    private static function texts(string $which, string $body): array
    {
        return ['title' => __("strategies.widgets.{$which}_title"), 'body' => __("strategies.widgets.{$which}_{$body}"), 'cta' => __("strategies.widgets.{$which}_cta"), 'success' => __("strategies.widgets.{$which}_success")];
    }
}
