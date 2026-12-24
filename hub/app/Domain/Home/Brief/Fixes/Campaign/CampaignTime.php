<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes\Campaign;

use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Home\Support\Moment;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** Cuándo sale la campaña de un punto (0.89.0): la próxima hora en que la ley deja escribir, con unos minutos para deshacerla. */
final readonly class CampaignTime
{
    /** Minutos entre aprobarla y que empiece a salir. */
    public const LEAD = 10;

    private const STEP = 5;

    /**
     * @param  CarbonImmutable  $at  en la zona del negocio
     * @param  bool  $soon  sale enseguida: la hora exacta se dice al aprobarla, porque corre mientras la hoja está abierta
     * @param  string|null  $why  por qué no sale enseguida: `outside_hours`, `sunday`, `holiday` o `date` (la fecha sugerida)
     */
    public function __construct(public CarbonImmutable $at, public bool $soon, public ?string $why) {}

    /** @param CarbonImmutable|null $on desde cuándo conviene enviarla */
    public static function next(Workspace $workspace, ?CarbonImmutable $on, CarbonImmutable $now): self
    {
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $zone = LegalWindow::timezoneFor($country, $workspace->timezone);
        $soonest = $now->setTimezone($zone)->addMinutes(self::LEAD)->ceilMinutes(self::STEP);
        $later = $on !== null && $on->greaterThan($soonest);
        $wanted = $later ? $on : $soonest;
        $closed = LegalWindow::closedReason($country, $wanted, $zone);

        return new self(LegalWindow::nextOpen($country, $wanted, $zone)->setTimezone($zone), $closed === null && ! $later, $closed ?? ($later ? 'date' : null));
    }

    /** «hoy a las 3:20 p. m.» */
    public function words(CarbonImmutable $now): string
    {
        return Moment::words($this->at, $this->at->getTimezone()->getName(), $now);
    }

    /** Lo que se compara al aprobar: con «enseguida» no importa que el reloj haya corrido; una hora fija sí. */
    public function mark(): string
    {
        return $this->soon ? 'soon' : $this->at->format('Y-m-d H:i');
    }
}
