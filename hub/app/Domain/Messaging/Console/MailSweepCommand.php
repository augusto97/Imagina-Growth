<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Email\Reception\AmazonInbox;
use Illuminate\Console\Command;

/**
 * Recoge los correos que se quedaron en Amazon (0.96.0): si el panel estuvo caído más de lo que Amazon insiste, ahí siguen hasta siete días.
 */
final class MailSweepCommand extends Command
{
    protected $signature = 'igr:mail:sweep';

    protected $description = 'Recoge los correos que se quedaron en Amazon porque el panel no respondió';

    public function handle(AmazonInbox $inbox): int
    {
        $count = $inbox->sweep();
        $this->line(trans_choice('{0} No se quedó ninguno.|{1} Se recogió uno.|[2,*] Se recogieron :count.', $count));

        return self::SUCCESS;
    }
}
