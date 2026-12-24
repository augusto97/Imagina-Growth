<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sheets\Exports\Sources\AppointmentsSource;
use App\Domain\Sheets\Exports\Sources\ChargesSource;
use App\Domain\Sheets\Exports\Sources\ContactsSource;
use App\Domain\Sheets\Exports\Sources\ExportSource;
use App\Domain\Sheets\Exports\Sources\FormSource;
use App\Domain\Sheets\Exports\Sources\LeadsSource;
use App\Domain\Sheets\Exports\Sources\SalesSource;

/** Lo que se puede guardar en una hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.2) y de dónde sale cada cosa. */
final class ExportSubjects
{
    /** Tema => los registros que trae. */
    public const RECORDS = [
        'leads' => ['lead'],
        'sales' => ['order', 'lead', 'charge'],
        'appointments' => ['appointment'],
        'charges' => ['charge'],
        'contacts' => ['contact'],
        'form' => ['submission', 'landing', 'widget', 'ad'],
    ];

    /** Clase de formulario => el registro de cada respuesta. */
    public const FORMS = ['site' => 'submission', 'landing' => 'landing', 'widget' => 'widget', 'ad' => 'ad'];

    /** Clase de formulario => el prefijo de su id público (en los anuncios, el de la cuenta de donde llegan). */
    public const FORM_IDS = ['site' => SiteForm::ID_PREFIX, 'landing' => LandingPage::ID_PREFIX, 'widget' => OnsiteWidget::ID_PREFIX, 'ad' => LeadAdSource::ID_PREFIX];

    public static function source(string $subject): ExportSource
    {
        return match ($subject) {
            'leads' => new LeadsSource,
            'sales' => new SalesSource,
            'appointments' => new AppointmentsSource,
            'charges' => new ChargesSource,
            'contacts' => new ContactsSource,
            'form' => new FormSource,
            default => throw new \InvalidArgumentException('No hay de dónde guardar «'.$subject.'».'),
        };
    }

    public static function exists(string $subject): bool
    {
        return isset(self::RECORDS[$subject]);
    }
}
