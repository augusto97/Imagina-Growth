<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Services\Leads\Models\LeadPipeline;

/** Cómo se llama lo que se guarda, con la palabra que usa el negocio: el nombre de su embudo, el de su formulario. */
final class ExportNames
{
    public static function of(ExportScope $scope): string
    {
        $name = match ($scope->subject) {
            'leads' => self::pipeline($scope->pipelineId),
            'form' => self::form($scope),
            default => null,
        };

        return trim((string) $name) !== '' ? trim((string) $name) : (string) __('sheets.subjects.'.$scope->subject);
    }

    /** El nombre del archivo nuevo: «Pinturas La 14 · Ventas». */
    public static function file(ExportScope $scope): string
    {
        return mb_substr($scope->workspace->name, 0, 80).' · '.self::of($scope);
    }

    /** Con un solo embudo, su nombre: «Pacientes», «Posibles compradores». El de fábrica se llama «Ventas» y aquí se confundiría con las ventas. */
    private static function pipeline(?string $id): ?string
    {
        if ($id !== null) {
            return LeadPipeline::query()->find($id)?->name;
        }
        $names = LeadPipeline::query()->limit(2)->pluck('name');

        return $names->count() === 1 && SheetLayout::plain((string) $names->first()) !== SheetLayout::plain((string) __('Ventas')) ? (string) $names->first() : null;
    }

    private static function form(ExportScope $scope): ?string
    {
        return match ($scope->form) {
            'site' => ($form = SiteForm::query()->find($scope->formId)) !== null ? ($form->name ?? $form->form_id) : null,
            'landing' => LandingPage::query()->find($scope->formId)?->name,
            'widget' => OnsiteWidget::query()->find($scope->formId)?->name,
            'ad' => ($source = LeadAdSource::query()->find($scope->formId)) !== null ? ExportForms::ad($source, (string) $scope->formKey) : null,
            default => null,
        };
    }
}
