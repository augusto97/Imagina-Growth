<?php

declare(strict_types=1);

namespace App\Domain\Cases\Actions;

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseApiFull;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Abre el caso que manda otro sistema por la API (0.94.0, docs/api-publica.md §7): una mesa de ayuda, un CRM o el programa del negocio.
 *
 * Dos sistemas que se copian los casos no paran solos: el aviso de uno abre otro allá, y ese, otro aquí. Por eso:
 *
 * - **La misma clave es el mismo caso**, hoy o dentro de un año (`$clientId`).
 * - **Lo mismo de la misma persona en el día es el mismo caso** mientras siga abierto, entrara por donde entrara: el mismo tipo, las mismas
 *   palabras y, si los dos lo dicen, el mismo pedido, cita o referencia.
 * - **Hay un tope al día** por persona y por negocio (`igr-public.cases`), aparte del que tiene la página pública. Repetir uno, o pedir uno que no
 *   se puede abrir, no lo gasta.
 *
 * Corre con el espacio de trabajo activo. Lo que no se puede, `CaseRefused` o `CaseApiFull`.
 */
final class OpenCaseFromApi
{
    /** De los últimos que tiene abiertos esa persona, cuántos se miran: más que el tope de un día. */
    private const LAST = 50;

    public function __construct(private readonly CaseDesk $desk) {}

    /** El caso; `wasRecentlyCreated` dice si es nuevo. */
    public function handle(Workspace $workspace, CaseInput $input, ?string $clientId): SupportCase
    {
        $open = fn (): SupportCase => $this->open($workspace, $input, $clientId);
        try {
            return Cache::lock('igr-case-api:'.$workspace->id.':'.$input->contact->id, 30)->block(12, $open); // dos llamadas iguales al tiempo
        } catch (LockTimeoutException) {
            return $open();
        }
    }

    private function open(Workspace $workspace, CaseInput $input, ?string $clientId): SupportCase
    {
        $made = ($clientId !== null ? SupportCase::query()->where('client_id', $clientId)->first() : null) ?? self::same($input);
        if ($made !== null) {
            return $made;
        }
        $limits = ['api:who:'.$workspace->id.':'.$input->contact->id => CaseLimits::max('api_per_person_per_day'), 'api:all:'.$workspace->id => CaseLimits::max('api_per_workspace_per_day')];
        foreach ($limits as $key => $max) {
            if (($seconds = CaseLimits::wait($key, $max)) !== null) {
                throw new CaseApiFull($seconds);
            }
        }
        $case = $this->desk->open($input, 'api', null, $clientId);
        foreach ($limits as $key => $max) {
            CaseLimits::allow($key, $max);
        }

        return $case;
    }

    private static function same(CaseInput $input): ?SupportCase
    {
        $flat = fn (?string $text): string => Str::lower(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
        $agree = fn (?string $a, ?string $b): bool => $a === null || $b === null || $a === $b;

        return SupportCase::query()->open()->where('contact_id', $input->contact->id)->where('kind', $input->kind)->where('created_at', '>', now()->subDay())->orderByDesc('id')->limit(self::LAST)->get()
            ->first(fn (SupportCase $c): bool => $flat($c->what) === $flat($input->what) && $agree($c->order_id, $input->orderId) && $agree($c->appointment_id, $input->appointmentId)
                && $agree($c->reference, $input->reference));
    }
}
