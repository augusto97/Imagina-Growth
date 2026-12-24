<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use Carbon\CarbonImmutable;

/** Lo que un negocio puede guardar en una hoja, con sus palabras: solo lo que usa. A quien no tiene agenda no se le habla de citas. */
final class ExportChoices
{
    public function __construct(private readonly WorkspaceFeatures $features) {}

    /** @return array{subjects: list<array{subject: string, name: string, pipelines: list<array{id: string, name: string}>}>, forms: list<array{form: string, form_id: string, form_key: string|null, name: string, where: string|null}>} */
    public function all(Workspace $workspace): array
    {
        $features = $this->features->for($workspace);
        $scope = fn (string $subject): ExportScope => new ExportScope($workspace, $subject, CarbonImmutable::createFromTimestamp(0));
        $forms = ExportForms::all();
        $uses = [
            'leads' => true,
            'sales' => $features['capabilities']['store'] === true || ExportSubjects::source('sales')->find($scope('sales'), 1) !== [],
            'appointments' => BookingService::query()->exists() || Appointment::query()->exists(),
            'charges' => $features['connections']['charges'],
            'contacts' => true,
            'form' => $forms !== [],
        ];
        $pipelines = LeadPipeline::query()->orderByDesc('is_default')->orderBy('id')->get(['id', 'name']);

        return [
            'subjects' => array_map(fn (string $subject): array => [
                'subject' => $subject,
                // Aquí se elige entre todos: «Respuestas» es cómo se llama la hoja de uno que no tiene nombre.
                'name' => $subject === 'form' ? (string) __('sheets.forms') : ExportNames::of($scope($subject)),
                // Con un solo embudo no hay nada que elegir.
                'pipelines' => $subject === 'leads' && $pipelines->count() > 1 ? array_values($pipelines->map(fn (LeadPipeline $p): array => ['id' => $p->publicId(), 'name' => $p->name])->all()) : [],
            ], array_keys(array_filter($uses))),
            'forms' => $forms,
        ];
    }
}
