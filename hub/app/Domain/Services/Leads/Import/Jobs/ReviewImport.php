<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Jobs;

use App\Domain\Services\Leads\Import\CheckLeads;
use App\Domain\Services\Leads\Import\Files\UnreadableFile;
use App\Domain\Services\Leads\Import\Files\Uploads;
use App\Domain\Services\Leads\Import\PrepareImport;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Lee (`reading`) o revisa (`checking`) el archivo de otro programa cuando es tan grande que no cabe en una petición (0.92.0). No trae
 * nada: al terminar, la persona ve sus columnas o cómo queda.
 */
final class ReviewImport implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1200;

    public int $tries = 2;

    public int $maxExceptions = 1;

    public function __construct(public string $workspaceIdValue, public string $importId)
    {
        $this->onQueue('analytics');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(CurrentWorkspace $current, PrepareImport $prepare, CheckLeads $check): void
    {
        $import = LeadImport::query()->find($this->importId);
        if ($import?->status === 'checking') {
            $check->handle($import, $current->get());
        }
        if ($import?->status !== 'reading') {
            return;
        }
        $paths = [];
        try {
            foreach (['deals' => $import->filename, 'people' => (string) $import->people_filename] as $kind => $name) {
                if (Uploads::has($import, $kind)) {
                    $paths[$kind] = ['path' => Uploads::open($import, $kind), 'name' => $name];
                }
            }
            if (isset($paths['deals'])) {
                $prepare->read($import, array_values($paths), $current->get());
            } elseif (isset($paths['people'])) {
                $prepare->addPeople($import, $paths['people'], $current->get());
            }
        } catch (UnreadableFile $e) {
            self::unread($import, $e->text());
        } finally {
            array_map(fn (array $file) => @unlink($file['path']), $paths);
        }
        Uploads::forget($import);
    }

    public function failed(?Throwable $e = null): void
    {
        $import = LeadImport::query()->withoutGlobalScopes()->where('workspace_id', $this->workspaceIdValue)->whereKey($this->importId)->first();
        if ($import?->status === 'reading') {
            self::unread($import, (string) __('No pudimos leer el archivo. Inténtalo otra vez o expórtalo por partes.'));
            Uploads::forget($import);
        } elseif ($import?->status === 'checking') {
            $import->forceFill(['status' => 'draft', 'errors' => [['row' => '', 'kind' => 'check', 'message' => (string) __('No pudimos revisar el archivo. Inténtalo otra vez.')]]])->save();
        }
    }

    /** Uno de contactos que no se pudo leer no se lleva lo que ya se había leído de los negocios. */
    private static function unread(LeadImport $import, string $message): void
    {
        $import->refresh();
        $import->forceFill(['status' => isset($import->facts['deals']) ? 'draft' : 'failed', 'errors' => [['row' => '', 'kind' => 'file', 'message' => $message]]])->save();
    }
}
