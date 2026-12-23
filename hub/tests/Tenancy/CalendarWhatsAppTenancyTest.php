<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * El WhatsApp propio de cada fecha comercial (0.85.0, M22; hub/CLAUDE.md §4): que un negocio tenga aprobado el de Navidad no se lo da a
 * otro, cada uno lo manda por su número, y nadie prepara el de un negocio ajeno.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00:00', 'America/Bogota'));
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => Http::sequence()->push(['id' => '1', 'status' => 'APPROVED'])->push(['id' => '2', 'status' => 'PENDING'])]);
    foreach (['a' => '1001', 'b' => '2002'] as $k => $waba) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'vertical' => 'store'])->save();
        app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp',
            'status' => 'active', 'is_default' => true, 'external_id' => $waba, 'config' => ['waba_id' => $waba, 'phone_number_id' => $waba, 'access_token' => 'token-'.$k]]));
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'api' => "/api/w/{$ws->publicId()}/calendar"];
    }
});

it('cada negocio tiene los suyos y los manda por su número', function () {
    $navidad = fn (object $w): array => (array) collect($this->actingAs($w->owner)->getJson("{$w->api}?days=120")->assertOk()->json('data'))->firstWhere('key', 'navidad');

    expect($this->actingAs($this->a->owner)->postJson("{$this->a->api}/navidad/whatsapp")->assertOk()->json('whatsapp.status'))->toBe('approved');
    expect($navidad($this->a)['campaign']['template_key'])->toBe('wa_date_navidad')
        // El aprobado de A no le sirve a B: sigue sin preparar y su campaña sale con la de siempre.
        ->and($navidad($this->b)['whatsapp'])->toMatchArray(['status' => 'missing', 'template_id' => null])
        ->and($navidad($this->b)['campaign']['template_key'])->toBe('wa_gal_promotion');

    expect($this->actingAs($this->b->owner)->postJson("{$this->b->api}/navidad/whatsapp")->assertOk()->json('whatsapp.status'))->toBe('review');
    expect($navidad($this->a)['whatsapp']['status'])->toBe('approved')
        ->and(DB::table('wa_templates')->where('name', 'igr_date_navidad')->orderBy('meta_template_id')->pluck('workspace_id')->all())->toBe([$this->a->ws->id, $this->b->ws->id]);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/1001/message_templates') && $r->hasHeader('Authorization', 'Bearer token-a'));
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/2002/message_templates') && $r->hasHeader('Authorization', 'Bearer token-b'));
});

it('nadie prepara el de un negocio ajeno', function () {
    $this->actingAs($this->a->owner)->postJson("{$this->b->api}/navidad/whatsapp")->assertNotFound();
    expect(DB::table('templates')->count())->toBe(0)->and(DB::table('wa_templates')->count())->toBe(0);
    Http::assertNothingSent();
});
