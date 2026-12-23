<?php

use App\Analytics\Ch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El detalle de un sitio (0.84.0): «Lo que llegó en las últimas 24 horas» cuenta lo que mandan su WordPress y sus visitas, no lo que
 * registra Imagina Growth por su cuenta (una cita agendada desde el chat no quiere decir que el sitio esté enviando datos).
 */

it('cuenta lo que llegó del sitio, no lo que pasó en la plataforma', function () {
    $this->useIngestInfrastructure();
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    [$site] = $this->connectedSite($ws);
    $at = now()->subHour()->utc()->format('Y-m-d H:i:s');
    app(Ch::class)->insert('events', array_map(fn (array $e): array => [
        'workspace_id' => (int) $ws->refresh()->ch_id, 'site_id' => (int) DB::table('sites')->where('id', $site->id)->value('ch_id'), 'event_id' => (string) Str::uuid7(),
        'event' => $e[0], 'source_type' => $e[1], 'occurred_at' => $at, 'received_at' => $at,
    ], [['page.viewed', 'browser'], ['page.viewed', 'browser'], ['order.paid', 'server'], ['booking.created', 'hub'], ['lead.created', 'hub']]));

    $events = $this->actingAs($owner)->getJson("/api/w/{$ws->publicId()}/sites/{$site->publicId()}")->assertOk()->json('events_24h');
    expect(collect($events)->pluck('c', 'event')->map(fn ($n) => (int) $n)->all())->toBe(['page.viewed' => 2, 'order.paid' => 1]);
});
