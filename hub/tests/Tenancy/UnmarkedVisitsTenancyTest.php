<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdVisitsFixtures;

/* Marcar citas viejas (0.94.0): las de otro negocio ni se ven, ni se marcan, ni se deshacen desde aquí. */

uses(AdVisitsFixtures::class);

afterEach(fn () => CarbonImmutable::setTestNow());

it('las citas de otro espacio de trabajo no se ven ni se marcan ni se deshacen', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->useIngestInfrastructure();
    Queue::fake();
    $owner = $this->userWith2fa(); // la misma persona es dueña de los dos
    [$a, $b] = [$this->workspaceFor($owner, 'A'), $this->workspaceFor($owner, 'B')];
    [$mine, $theirs] = array_map(function ($ws) {
        $this->visitService($ws);

        return $this->visit($this->visitContact($ws, 'Ana'), '2026-12-10 15:00:00', [], '2026-12-12 15:00:00');
    }, [$a, $b]);
    $status = fn ($visit) => DB::table('appointments')->where('id', $visit->id)->value('status');
    $path = fn ($ws, string $more = '') => "/api/w/{$ws->publicId()}/bookings/unmarked{$more}";

    expect(array_column($this->actingAs($owner)->getJson($path($a))->assertOk()->json('data'), 'id'))->toBe([$mine->publicId()]);
    $this->postJson($path($a), ['marks' => [['id' => $theirs->publicId(), 'arrived' => true]]])->assertOk()->assertJson(['marked' => 0, 'skipped' => 1, 'undo' => null]);
    expect($status($theirs))->toBe('booked');

    $token = $this->postJson($path($b), ['marks' => [['id' => $theirs->publicId(), 'arrived' => true]]])->assertOk()->json('undo');
    $this->postJson($path($a, '/undo'), ['undo' => $token])->assertUnprocessable();
    expect($status($theirs))->toBe('completed');

    $this->actingAs($this->userWith2fa())->getJson($path($a))->assertNotFound();
});
