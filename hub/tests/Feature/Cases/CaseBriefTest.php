<?php

declare(strict_types=1);

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Morning\MorningNotices;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Home\Support\BriefFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class, BriefFixtures::class);

/*
 * Los casos en «Para hoy» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.8): lo que se venció sin resolver y lo que se vence hoy, en un solo punto,
 * con la misma cifra de la lista que abre.
 */

beforeEach(fn () => casSetup($this));

/** Uno que hay que responder ese día. */
function cbrDue($test, string $day, array $more = []): SupportCase
{
    $case = casOpen($test, $more + ['tell' => false]);
    DB::table('support_cases')->where('id', $case->id)->update(['due_at' => CarbonImmutable::parse($day.' 23:59:59', 'America/Bogota')->utc()]);

    return $case->refresh();
}

/** El punto de los casos de esa persona, si sale. */
function cbrPoint($test, ?User $user = null, WorkspaceRole $role = WorkspaceRole::Owner): ?BriefPoint
{
    $points = array_values(array_filter($test->brief($test->ws, $user ?? $test->owner, $role)->all(), fn (BriefPoint $p) => str_starts_with($p->key, 'cases_')));
    expect(count($points))->toBeLessThan(2);

    return $points[0] ?? null;
}

it('sin nada vencido ni por vencerse hoy no dice nada', function () {
    expect(cbrPoint($this))->toBeNull();
    cbrDue($this, '2027-01-05');
    expect(cbrPoint($this))->toBeNull();
});

it('uno que se venció se abre de un toque, y se quita cuando se responde', function () {
    $case = cbrDue($this, '2026-12-30');
    $point = cbrPoint($this);
    expect($point)->key->toBe('cases_late')->group->toBe('cases')->urgency->toBe(BriefPoint::LOSING)->dismissible->toBeFalse()->magnitude->toBe(1.0)
        ->title->toBe('1 caso se venció sin resolver')
        ->why->toBe('El '.$case->number.' era para el 30 de diciembre. Respóndelo hoy o dale más tiempo: tu cliente sigue esperando.')
        ->action->toBe('Ver el caso')
        ->fix->toBe(['kind' => 'link', 'to' => 'casos?estado=late&caso='.$case->publicId()]);

    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te mandamos otro hoy.', [], false, $this->owner->id));
    expect(cbrPoint($this))->toBeNull();
});

it('varios llevan a la lista con la misma cifra, y los que se vencen hoy van en el mismo punto', function () {
    foreach (['2026-12-30', '2026-12-28', '2027-01-04', '2026-12-29', '2027-01-04', '2026-12-31', '2027-01-20'] as $day) {
        cbrDue($this, $day);
    }
    $point = cbrPoint($this);
    $totals = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/cases?state=late")->assertOk()->json('totals');
    expect($point)->key->toBe('cases_late')->magnitude->toBe((float) $totals['late'])
        ->title->toBe('4 casos se vencieron sin resolver')
        ->why->toBe('El más viejo era para el 28 de diciembre. Respóndelos hoy o dales más tiempo: tus clientes siguen esperando. Hoy se vencen 2 más.')
        ->action->toBe('Ver los casos')
        ->fix->toBe(['kind' => 'link', 'to' => 'casos?estado=late']);
});

it('lo que se vence hoy sale hoy, aunque lo de los demás días todavía dé espera', function () {
    $case = cbrDue($this, '2027-01-04');
    cbrDue($this, '2027-01-05');
    expect(cbrPoint($this))->key->toBe('cases_today')->title->toBe('1 caso se vence hoy')
        ->why->toBe('Es el '.$case->number.'. Si hoy no alcanzas, dale más tiempo y cuéntale por qué.')
        ->fix->toBe(['kind' => 'link', 'to' => 'casos?estado=soon&caso='.$case->publicId()]);

    cbrDue($this, '2027-01-04');
    expect(cbrPoint($this))->title->toBe('2 casos se vencen hoy')->why->toBe('Si hoy no alcanzas con alguno, dale más tiempo y cuéntale por qué a tu cliente.')
        ->fix->toBe(['kind' => 'link', 'to' => 'casos?estado=soon']);
    // A la noche ya terminó el día en el negocio, aunque en UTC sea otro.
    $this->travelTo(CarbonImmutable::parse('2027-01-04 20:30', 'America/Bogota'));
    expect(cbrPoint($this)?->key)->toBe('cases_today');
    $this->travelTo(CarbonImmutable::parse('2027-01-05 00:00:30', 'America/Bogota'));
    expect(cbrPoint($this))->key->toBe('cases_late')->title->toBe('2 casos se vencieron sin resolver');
});

it('cada quien ve los suyos, y quien no atiende no ve ninguno', function () {
    $agent = casAgent($this);
    $mine = cbrDue($this, '2026-12-30', ['ownerId' => $agent->id]);
    cbrDue($this, '2026-12-28');
    expect(cbrPoint($this)?->title)->toBe('2 casos se vencieron sin resolver')
        ->and(cbrPoint($this, $agent, WorkspaceRole::Agent)?->fix['to'])->toBe('casos?estado=late&caso='.$mine->publicId())
        ->and(cbrPoint($this, casAgent($this), WorkspaceRole::Agent))->toBeNull()
        ->and(cbrPoint($this, null, WorkspaceRole::Viewer))->toBeNull();
});

it('sale al lado de los pagos por revisar, y en el resumen de la mañana con las mismas palabras', function () {
    cbrDue($this, '2026-12-30');
    DB::table('payment_links')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '100000.00', 'currency' => 'COP',
        'status' => 'pending', 'created_via' => 'inbox', 'review_reason' => 'short', 'received_amount' => '60000.00', 'created_at' => now()->subHours(3), 'updated_at' => now()]);
    $top = $this->keys($this->brief($this->ws, $this->owner)->top);
    expect($top)->toContain('payments_review', 'cases_late')->and(array_search('cases_late', $top, true))->toBeGreaterThan(array_search('payments_review', $top, true));

    $told = casIn($this, fn () => app(MorningNotices::class)->today($this->ws, BriefContext::for($this->ws, WorkspaceRole::Owner, (string) $this->owner->id), $this->owner));
    expect(collect($told->points)->firstWhere('key', 'cases_late'))->toMatchArray(['title' => '1 caso se venció sin resolver', 'action' => 'Ver el caso']);
});
