<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Email\Mailbox\MailSilence;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Cada hora (0.96.0): las direcciones donde siempre llegaban correos y dejaron de llegar (`MailSilence`). */
final class MailSilenceCommand extends Command
{
    protected $signature = MailSilence::TASK;

    protected $description = 'Avisa de las direcciones de correo a las que dejó de llegarles lo de siempre';

    public function handle(MailSilence $silence): int
    {
        $this->line('Direcciones de las que se avisó: '.$silence->watch(CarbonImmutable::now()));

        return self::SUCCESS;
    }
}
