<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Services\Leads\Import\BroughtNote;
use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Import\Fields;
use App\Domain\Services\Leads\Import\Findings;
use App\Domain\Services\Leads\Import\Gaps;
use App\Domain\Services\Leads\Import\IssueFile;
use App\Domain\Services\Leads\Import\Proposal;
use App\Domain\Services\Leads\Import\SheetFacts;
use App\Domain\Services\Leads\Import\Tally;
use App\Domain\Services\Leads\Import\Words;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Gate;

/** Un embudo que se está trayendo de otro programa, como lo pinta el panel (0.92.0). */
final class LeadImportPresenter
{
    public function __construct(private readonly Proposal $proposal) {}

    /** @return array<string, mixed> lo que se ve en la lista de los que ya se trajeron */
    public static function summary(LeadImport $import, ?User $by): array
    {
        return [
            'id' => $import->publicId(), 'source' => $import->source, 'program' => BroughtNote::program($import->source), 'filename' => $import->filename, 'people_filename' => $import->people_filename,
            'status' => $import->status, 'by' => $by?->name, 'totals' => $import->totals ?? Tally::ZERO,
            'created_at' => $import->created_at?->toIso8601String(), 'started_at' => $import->started_at?->toIso8601String(), 'finished_at' => $import->finished_at?->toIso8601String(),
            'undo_until' => $import->undoUntil()?->toIso8601String(), 'undone_at' => $import->undone_at?->toIso8601String(),
            // Lo que se empezó y no terminó: seguir es continuar desde ahí, o terminar de deshacer.
            'can_resume' => $import->status === 'failed' && $import->started_at !== null && $import->undo === null && $import->facts !== null,
            'can_discard' => self::discardable($import),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(LeadImport $import, Workspace $workspace, ?User $by): array
    {
        $deals = SheetFacts::from($import->facts['deals'] ?? null);
        $people = SheetFacts::from($import->facts['people'] ?? null);
        $choices = Choices::from($import->choices);
        $deciding = $choices !== null && in_array($import->status, LeadImport::OPEN, true);

        return self::summary($import, $by) + [
            'rows' => $deals->rows ?? 0,
            'done' => $import->totals['rows'] ?? 0,
            'truncated' => $deals->truncated ?? false,
            'untitled' => $deals->untitled ?? false,
            'unread' => $import->facts['unread'] ?? [],
            'other_sheets' => $import->facts['other_sheets'] ?? [],
            'same_file' => $import->started_at === null ? self::before($import) : null,
            'columns' => $deciding && $deals !== null ? self::columns($deals, $choices->columns) : [],
            'people_columns' => $deciding && $people !== null ? self::columns($people, $choices->people) : [],
            'people_rows' => $people->rows ?? 0,
            'fields' => $deciding ? ['deals' => Fields::for('deals'), 'people' => Fields::for('people'), 'many' => Fields::MANY] : null,
            'match' => $deciding ? $this->match($import, $choices) : null,
            'here' => $deciding ? $this->here($workspace) : null,
            'missing' => $deciding ? Gaps::of($import, $workspace) : [],
            'preview' => $import->preview === null ? null : ['issues' => self::inOrder($import->preview['issues'] ?? [])] + $import->preview,
            'issues' => self::inOrder($import->errors ?? []),
            'issues_file' => IssueFile::available($import) && self::canDownload($import),
            'undo' => $import->undo === null ? null : self::undone($import->undo),
            'board' => $import->status === 'completed' ? self::board($import) : null,
        ];
    }

    /**
     * En el orden del archivo: las otras ventas de una misma persona se deciden al final.
     *
     * @param  array<int, array{row?: string, kind: string, message: string}>  $issues
     * @return list<array{row?: string, kind: string, message: string}>
     */
    private static function inOrder(array $issues): array
    {
        usort($issues, fn (array $a, array $b) => strnatcmp($a['row'] ?? '', $b['row'] ?? ''));

        return $issues;
    }

    /** El embudo donde quedó la mayoría, para abrir ese; null si es el principal, que es el que se abre solo. */
    private static function board(LeadImport $import): ?string
    {
        $id = Lead::query()->where('import_id', $import->id)->whereNotNull('pipeline_id')->groupBy('pipeline_id')->orderByRaw('sum(won_at is null and lost_at is null) desc, count(*) desc')->value('pipeline_id');
        $pipeline = $id === null ? null : LeadPipeline::query()->whereKey($id)->first();

        return $pipeline === null || $pipeline->is_default ? null : $pipeline->publicId();
    }

    /** Trae datos personales: lo baja quien subió el archivo o quien puede exportar contactos. */
    public static function canDownload(LeadImport $import): bool
    {
        return $import->user_id === auth()->id() || Gate::allows('ws.exportContacts');
    }

    /** Una que no ha traído nada y nadie está leyendo ni revisando. */
    public static function discardable(LeadImport $import): bool
    {
        return $import->started_at === null && in_array($import->status, [...LeadImport::OPEN, 'failed'], true);
    }

    /**
     * @param  list<string>  $chosen
     * @return list<array{name: string, filled: int, examples: list<string>, is: string}>
     */
    private static function columns(SheetFacts $sheet, array $chosen): array
    {
        return array_map(fn (array $column, string $is) => $column + ['is' => $is], $sheet->columns, $chosen);
    }

    /**
     * Lo que trae el archivo y con qué va cada cosa. Los responsables, con su ID público.
     *
     * @return array<string, mixed>
     */
    private function match(LeadImport $import, Choices $choices): array
    {
        $found = Findings::from($import->facts['found'] ?? null);
        $rows = [];
        foreach ($found->stages ?? [] as $stage) {
            $rows[Words::group($stage['pipeline'])] = ($rows[Words::group($stage['pipeline'])] ?? 0) + $stage['rows'];
        }

        return [
            'order' => $choices->order, 'order_known' => $found?->order !== null, 'example' => $found?->example,
            'currency' => $choices->currency, 'currency_known' => $found?->currencyKnown() ?? false, 'country' => $choices->country, 'existing' => $choices->existing,
            'pipelines' => array_map(fn (array $p) => $p + ['rows' => $rows[Words::group($p['name'])] ?? 0], $choices->pipelines),
            'stages' => array_map(fn (array $s) => $s + ['to' => $choices->stage($s['pipeline'], $s['name'])], $found?->open() ?? []),
            'statuses' => self::pairs($found->statuses ?? [], $choices->statuses),
            'owners' => array_map(fn (array $o) => ['to' => is_string($o['to']) ? PrefixedId::encode(User::ID_PREFIX, $o['to']) : null] + $o, self::pairs($found->owners ?? [], $choices->owners)),
            'reasons' => self::pairs($found->reasons ?? [], $choices->reasons),
        ];
    }

    /**
     * @param  list<array{name: string, rows: int}>  $found
     * @param  list<array{name: string, to: string|null}>  $pairs
     * @return list<array{name: string, rows: int, to: string|null}>
     */
    private static function pairs(array $found, array $pairs): array
    {
        $to = Choices::index($pairs);

        return array_map(fn (array $value) => $value + ['to' => $to[Words::group($value['name'])] ?? null], $found);
    }

    /** @return array<string, mixed> con qué se puede emparejar */
    private function here(Workspace $workspace): array
    {
        return [
            'pipelines' => Proposal::pipelines($workspace)->map(fn (LeadPipeline $p) => ['id' => $p->publicId(), 'name' => $p->name, 'stages' => $p->stages])->values()->all(),
            'team' => array_map(fn (User $u) => ['id' => $u->publicId(), 'name' => $u->name], Proposal::team($workspace)),
            'reasons' => array_values($this->proposal->reasonsHere()),
            'currency' => $workspace->currency,
        ];
    }

    /** @return array{at: string|null, id: string}|null si este mismo archivo ya se trajo */
    private static function before(LeadImport $import): ?array
    {
        $same = LeadImport::query()->where('file_hash', $import->file_hash)->whereKeyNot($import->id)->whereNotNull('started_at')->whereNull('undone_at')->latest('started_at')->first();

        return $same === null ? null : ['id' => $same->publicId(), 'at' => $same->started_at?->toIso8601String()];
    }

    /**
     * @param  array<string, mixed>  $undo
     * @return array<string, mixed>
     */
    private static function undone(array $undo): array
    {
        return ['left' => self::left($undo['left'] ?? [])] + array_intersect_key($undo, array_flip(['leads', 'kept_leads', 'people', 'kept_people', 'restored', 'stages', 'kept_stages', 'why']));
    }

    /**
     * Las ventas que se quedaron: de quién es cada una, qué es y por qué. Se miran ahora: la que alguien borró después ya no sale.
     *
     * @param  list<array{lead: string, why: string}>  $left
     * @return list<array{lead: string, why: string, name: string|null, about: string|null}>
     */
    private static function left(array $left): array
    {
        $ids = array_filter(array_map(fn (array $kept) => PrefixedId::decode(Lead::ID_PREFIX, $kept['lead']), $left));
        $leads = $ids === [] ? collect() : Lead::query()->with('contact')->whereIn('id', $ids)->get()->keyBy(fn (Lead $lead) => $lead->publicId());

        return array_values(array_filter(array_map(function (array $kept) use ($leads): ?array {
            $lead = $leads->get($kept['lead']);
            $name = $lead?->contact?->displayName() ?? '';

            return $lead === null ? null : ['lead' => $kept['lead'], 'why' => $kept['why'], 'name' => $name !== '' ? $name : null, 'about' => $lead->service ?? BroughtLeads::name($lead)];
        }, $left)));
    }
}
