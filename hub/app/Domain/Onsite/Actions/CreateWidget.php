<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Actions;

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * Crea un widget en borrador con los valores por defecto de su tipo (WidgetSchema::defaults) y su quiz de ejemplo
 * (modulos.md M12). Lo usan «Nuevo widget» de En el sitio, la galería de plantillas (WidgetTemplates) y las
 * estrategias, que ajustan los textos, el cupón, el disparador, el diseño o el quiz con `overrides`. El diseño de
 * fábrica lleva el color del kit de marca (`BrandKit::widgetDesign`). Queda en la auditoría.
 */
final class CreateWidget
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array{content?: array<string, mixed>, consent_config?: array<string, mixed>, coupon_config?: array<string, mixed>, targeting?: array<string, mixed>, design?: array<string, mixed>, quiz?: array<string, mixed>}  $overrides
     */
    public function handle(string $name, string $kind, ?string $siteId, ?string $userId, array $overrides = []): OnsiteWidget
    {
        $built = $this->build($kind, $overrides);
        $quiz = $built['quiz'];
        unset($built['quiz']);
        $widget = DB::transaction(function () use ($name, $kind, $siteId, $userId, $built, $quiz): OnsiteWidget {
            $widget = OnsiteWidget::query()->create([
                'workspace_id' => $this->current->id(),
                'site_id' => $siteId,
                'name' => trim($name),
                'kind' => $kind,
                'created_by' => $userId,
            ] + $built);
            if (is_array($quiz)) {
                Quiz::query()->create(['widget_id' => $widget->id] + $quiz);
            }

            return $widget;
        });
        $this->audit->handle('onsite_widget.created', $widget, ['name' => $widget->name, 'kind' => $widget->kind], $this->current->id());

        return $widget;
    }

    /**
     * Lo que tendría el widget nuevo sin guardarlo: lo usan `handle` y la miniatura de cada plantilla de la galería
     * (`WidgetPreview::template`, 0.34.0, W11).
     *
     * @param  array{content?: array<string, mixed>, consent_config?: array<string, mixed>, coupon_config?: array<string, mixed>, targeting?: array<string, mixed>, design?: array<string, mixed>, quiz?: array<string, mixed>}  $overrides
     * @return array{targeting: array<string, mixed>, design: array<string, mixed>, content: array<string, mixed>, variants: list<array<string, mixed>>, consent_config: array<string, mixed>, coupon_config: array<string, mixed>, quiz: array<string, mixed>|null}
     */
    public function build(string $kind, array $overrides = []): array
    {
        $defaults = WidgetSchema::defaults($kind);
        // Kit de marca (0.30.0, A10): un widget nuevo sale con el color del negocio; lo que pide quien lo crea gana.
        $defaults['design'] = BrandKit::widgetDesign($kind, $defaults['design'], BrandKit::color($this->current->get()));
        $content = array_replace($defaults['content'], $overrides['content'] ?? []);
        if (is_array($defaults['content']['wa'] ?? null) && is_array($overrides['content']['wa'] ?? null)) {
            // El botón de WhatsApp de una plantilla o estrategia trae el número y el texto: lo demás sale de fábrica (W9).
            $content['wa'] = array_replace($defaults['content']['wa'], $overrides['content']['wa']);
        }
        $design = array_replace($defaults['design'], $overrides['design'] ?? []);

        return [
            'targeting' => array_replace($defaults['targeting'], $overrides['targeting'] ?? []),
            'design' => $design,
            'content' => $content,
            'variants' => [['key' => 'a', 'weight' => 100, 'design' => $design, 'content' => $content]],
            'consent_config' => array_replace($defaults['consent_config'], $overrides['consent_config'] ?? []),
            'coupon_config' => array_replace($defaults['coupon_config'], $overrides['coupon_config'] ?? []),
            'quiz' => is_array($defaults['quiz']) ? array_replace($defaults['quiz'], $overrides['quiz'] ?? []) : null,
        ];
    }
}
