<?php

declare(strict_types=1);

namespace App\Domain\Templates;

use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Actions\SwitchWaTemplate;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use Illuminate\Support\ServiceProvider;

/** Plantillas y contenido (modulos.md M08). */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LiquidSandbox::class);
        $this->app->bind(TemplateRenderer::class, LiquidTemplateRenderer::class);
    }

    public function boot(): void
    {
        // Meta aprobó el cambio de una plantilla en uso (aviso o sincronización): desde aquí sale el nuevo (0.78.0).
        WaTemplate::updated(function (WaTemplate $template): void {
            if ($template->wasChanged('status') && $template->isApproved()) {
                app(SwitchWaTemplate::class)->handle($template);
            }
        });
    }
}
