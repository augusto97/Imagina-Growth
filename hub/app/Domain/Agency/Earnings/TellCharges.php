<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Alerts\AgencyPeople;
use App\Domain\Agency\Alerts\AgencyPerson;
use App\Domain\Agency\Mail\ChargesDueMail;
use App\Domain\Agency\Models\AgencyClientPrice;
use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Loyalty\Support\MoneyText;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Realtime\NoticeCreated;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Data\BrandingData;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Hoy te toca cobrarle a…» (0.94.0, docs/avisos.md §2): el día del cobro, desde las 8 de la mañana de la agencia, un solo aviso con todos los de ese
 * día y su valor, en la campana y por correo. Solo a los dueños de la agencia (`ChargeNotices` dice por dónde). Lo que ya se avisó queda en
 * `told_on`: pasar cada hora no lo repite, y tampoco avisa de uno que ya está marcado como cobrado.
 */
final class TellCharges
{
    public const KIND = 'agency.charge_due';

    private const FROM_HOUR = 8;

    /** Cuántos nombres caben en la campana; el correo los trae todos. */
    private const SHOWN = 4;

    public function __construct(private readonly CurrentWorkspace $current, private readonly Branding $branding) {}

    /** @return int cuántos cobros avisó */
    public function handle(string $accountId): int
    {
        $zone = AgencyCalendar::timezone($accountId);
        $now = CarbonImmutable::now($zone);
        $today = $now->toDateString();
        if ($now->hour < self::FROM_HOUR) {
            return 0;
        }
        $due = $this->due($accountId, $zone, $today);
        // Queda dicho antes de mandarlo: dos relojes a la vez no avisan dos veces.
        $told = $due === [] ? 0 : AgencyClientPrice::query()->whereIn('id', array_map(fn (array $d): string => $d['charge']->price->id, $due))
            ->where(fn ($q) => $q->whereNull('told_on')->orWhere('told_on', '<', $today))->update(['told_on' => $today]);
        if ($told === 0) {
            return 0;
        }
        $owners = DB::table('account_user')->where('account_id', $accountId)->where('role', AccountRole::AgencyOwner->value)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        $agency = (string) DB::table('accounts')->where('id', $accountId)->value('name');
        foreach (AgencyPeople::of($accountId) as $person) {
            $home = in_array($person->id, $owners, true) ? Workspace::query()->find($person->homeId) : null;
            if ($home === null) {
                continue;
            }
            try {
                $this->current->run($home, fn () => WorkspaceLocale::run($home, fn () => $this->tell($person, $home, $accountId, $agency, $due, $this->branding->for($home))));
            } catch (Throwable $e) {
                report($e); // a los demás sí les llega
            }
        }

        return count($due);
    }

    /**
     * Los cobros de hoy que nadie ha marcado ni avisado.
     *
     * @return list<array{name: string, charge: Charge}>
     */
    private function due(string $accountId, string $zone, string $today): array
    {
        $clients = Workspace::query()->where('account_id', $accountId)->whereNull('closed_at')->when(AgencyHome::own($accountId), fn ($q, Workspace $own) => $q->whereKeyNot($own->id))
            ->orderBy('name')->get(['id', 'name', 'closed_at']);
        $out = [];
        foreach (AgencyEarnings::charges($accountId, $clients, $zone) as $id => $charges) {
            $charge = $charges->pending($today);
            if ($charge !== null && $charge->on === $today && $charge->price->told_on?->toDateString() !== $today) {
                $out[] = ['name' => (string) $clients->firstWhere('id', $id)?->name, 'charge' => $charge];
            }
        }

        return $out;
    }

    /** @param  non-empty-list<array{name: string, charge: Charge}>  $due */
    private function tell(AgencyPerson $person, Workspace $home, string $accountId, string $agency, array $due, BrandingData $brand): void
    {
        $wants = ChargeNotices::for($accountId, $person->id);
        $lines = array_map(fn (array $d): array => ['name' => $d['name'], 'amount' => self::amount($d['charge']->price)], $due);
        $title = count($due) === 1 ? __('Hoy te toca cobrarle a :name', ['name' => $lines[0]['name']]) : __('Hoy te toca cobrarles a :n clientes', ['n' => count($due)]);
        $url = '/w/'.$home->publicId().'/agencia';
        if ($wants['in_app']) {
            $row = Notice::query()->create(['workspace_id' => $home->id, 'user_id' => $person->id, 'kind' => self::KIND, 'title' => $title, 'body' => self::body($lines), 'url' => $url]);
            event(new NoticeCreated($home->id, $person->id, $row->publicId()));
        }
        if ($wants['email'] && PlatformMail::available() && filter_var($person->email, FILTER_VALIDATE_EMAIL) !== false) {
            $base = rtrim((string) ($brand->panelUrl ?: config('app.url')), '/');
            Mail::to($person->email)->send((new ChargesDueMail($title, $lines, $base.$url, $agency, $brand))->locale(app()->getLocale()));
        }
    }

    /** @param  non-empty-list<array{name: string, amount: string}>  $lines */
    private static function body(array $lines): string
    {
        if (count($lines) === 1) {
            return $lines[0]['amount'];
        }
        $shown = array_map(fn (array $l): string => $l['name'].', '.$l['amount'], array_slice($lines, 0, self::SHOWN));
        $more = count($lines) - count($shown);

        return implode(' · ', $shown).($more > 0 ? ' · '.trans_choice('{1} y 1 más|[2,*] y :count más', $more) : '');
    }

    private static function amount(AgencyClientPrice $price): string
    {
        $amount = MoneyText::format($price->amount, $price->currency, str_replace('_', '-', app()->getLocale()));

        return match ($price->every) {
            AgencyClientPrice::QUARTER => (string) __(':amount de tres meses', ['amount' => $amount]),
            AgencyClientPrice::YEAR => (string) __(':amount del año', ['amount' => $amount]),
            default => $amount,
        };
    }
}
