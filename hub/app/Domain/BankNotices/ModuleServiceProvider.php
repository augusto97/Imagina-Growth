<?php

declare(strict_types=1);

namespace App\Domain\BankNotices;

use App\Domain\BankNotices\Brief\BankPaymentBriefSource;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Messaging\Email\Mailbox\MailTaker;
use Illuminate\Support\ServiceProvider;

/**
 * Los avisos de pago del banco que llegan por correo (0.96.0, docs/diseno/correo-que-entra.md §5): los lee como alguien los enseñó, dice de quién
 * puede ser cada pago y lo confirma con un toque por la misma puerta de siempre.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([TakeBankNotice::class], MailTaker::TAG);
        $this->app->tag([BankPaymentBriefSource::class], BriefSource::TAG); // «Para hoy»
    }
}
