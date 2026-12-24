<?php

declare(strict_types=1);

namespace App\Domain\Cases\Console;

use App\Domain\Cases\Support\CaseUploads;
use Illuminate\Console\Command;

/** Borra lo que alguien subió en una página pública de los casos y no envió (0.91.0, `CaseUploads`). Cada hora. */
final class CaseUploadsCommand extends Command
{
    protected $signature = 'igr:cases:sweep-uploads';

    protected $description = 'Borra los archivos que se subieron para un caso y no se enviaron';

    public function handle(): int
    {
        $this->line(sprintf('%d carpetas borradas.', CaseUploads::sweep()));

        return self::SUCCESS;
    }
}
