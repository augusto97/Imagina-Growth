<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Workspaces\Models\Workspace;

/** Lo que falta decidir para poder ver cómo queda un embudo (0.92.0): qué es y qué hacer, en palabras. */
final class Gaps
{
    /** @return list<array{what: 'reach'|'link'|'order'|'stages'|'full', message: string}> */
    public static function of(LeadImport $import, Workspace $workspace): array
    {
        $choices = Choices::from($import->choices);
        $found = Findings::from($import->facts['found'] ?? null);
        if ($choices === null || $found === null) {
            return [];
        }
        $gaps = [];
        $reach = ['phone', 'email'];
        if (array_intersect($reach, $choices->columns) === []) {
            if (array_intersect($reach, $choices->people) === []) {
                $gaps[] = ['what' => 'reach', 'message' => (string) __('Ninguna columna trae el teléfono ni el correo: no habría cómo contactar a nadie. Sube también el archivo de los contactos.')];
            } elseif (! self::linked($choices)) {
                $gaps[] = ['what' => 'link', 'message' => (string) __('No hay cómo saber de quién es cada negocio: elige en los dos archivos la columna con el ID o el nombre del contacto.')];
            }
        }
        if ($choices->order === null) {
            $gaps[] = ['what' => 'order', 'message' => (string) __('Dinos cómo están escritas las fechas: «:date» se puede leer de dos formas.', ['date' => (string) $found->example])];
        }
        if ($found->manyStages) {
            $gaps[] = ['what' => 'stages', 'message' => (string) __('La columna que elegiste como etapa trae más de :max valores distintos: esa no parece ser la etapa.', ['max' => Findings::MAX_STAGES])];
        }
        foreach (StagePlan::build($choices, Proposal::pipelines($workspace))->full as $name) {
            $gaps[] = ['what' => 'full', 'message' => (string) __('En «:name» no caben tantas etapas (máximo :max): empareja algunas con las que ya tiene.', ['name' => $name, 'max' => StagePlan::MAX_STAGES])];
        }

        return $gaps;
    }

    /** ¿Hay una columna en los dos archivos que diga de quién es? */
    private static function linked(Choices $choices): bool
    {
        $named = fn (array $columns): bool => array_intersect(['contact_name', 'first_name'], $columns) !== [];

        return (in_array('contact_id', $choices->columns, true) && in_array('contact_id', $choices->people, true)) || ($named($choices->columns) && $named($choices->people));
    }
}
