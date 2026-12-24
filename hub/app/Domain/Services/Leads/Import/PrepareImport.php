<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Import\Files\UnreadableFile;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** De un archivo recién subido a un borrador: lo lee, reconoce sus columnas y propone con qué se empareja cada cosa (0.92.0). */
final class PrepareImport
{
    public function __construct(private readonly ReadFile $reader, private readonly Proposal $proposal) {}

    /**
     * @param  list<array{path: string, name: string}>  $files
     *
     * @throws UnreadableFile
     */
    public function read(LeadImport $import, array $files, Workspace $workspace): void
    {
        $this->reader->handle($import, $files, $workspace);
        $deals = SheetFacts::from($import->facts['deals'] ?? null);
        $people = SheetFacts::from($import->facts['people'] ?? null);
        $this->match($import, new Choices($deals->guess ?? [], $people->guess ?? [], null, self::currency($deals) ?? $workspace->currency, (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO')), $workspace);
        $import->save();
    }

    /**
     * El archivo de los contactos, subido después. Lo que ya se había decidido se queda.
     *
     * @param  array{path: string, name: string}  $file
     *
     * @throws UnreadableFile
     */
    public function addPeople(LeadImport $import, array $file, Workspace $workspace): void
    {
        $this->reader->addPeople($import, $file, $workspace);
        $choices = Choices::from($import->choices);
        if ($choices !== null) {
            $choices->people = SheetFacts::from($import->facts['people'] ?? null)->guess ?? [];
            $this->match($import, $choices, $workspace, scan: false);
        }
        $import->save();
    }

    /** La moneda que dice el título de los valores («Precio USD», «Valor en dólares»). */
    private static function currency(?SheetFacts $deals): ?string
    {
        $value = array_search('value', $deals->guess ?? [], true);

        return $deals === null || $value === false ? null : Currencies::beside($deals->headers()[$value] ?? '');
    }

    /** Con las columnas elegidas, mira qué etapas, responsables y motivos hay, y propone lo que falta por decidir. */
    public function match(LeadImport $import, Choices $choices, Workspace $workspace, bool $scan = true): void
    {
        $sheet = SheetFacts::from($import->facts['deals'] ?? null);
        $found = $scan ? null : Findings::from($import->facts['found'] ?? null);
        if ($found === null && $sheet !== null) {
            $found = Findings::in(StoredRows::read($import, 'deals', $sheet->parts), Mapping::from($choices->columns), CarbonImmutable::now($workspace->timezone)->toDateString());
        }
        if ($found === null) {
            return;
        }
        $import->forceFill(['status' => 'draft', 'preview' => null, 'errors' => null, 'facts' => ['found' => $found->toArray()] + (array) $import->facts, 'choices' => $this->proposal->fill($workspace, $found, $choices)->toArray()]);
    }
}
