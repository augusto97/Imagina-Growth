<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Notices\Models\Notice;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Sheets\Exports\ExportIndex;
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Testing\FakeSheets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Connections\Support\ConnectionFixtures;
use Tests\Feature\Sheets\Support\SheetsWorld;

/*
 * Lo que pasa con cada hoja cuando algo cambia alrededor (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): se desconecta Google, se conecta
 * otra cuenta, Google quita el permiso, borran el archivo o el negocio cambia de moneda. Y a quién se le avisa.
 */

uses(ConnectionFixtures::class, SheetsWorld::class);

beforeEach(function () {
    $this->setUpConnections();
    $this->travelTo('2027-02-10 15:00:00');
    Queue::fake([WriteSheet::class]);
    Mail::fake();
    $this->sheets = FakeSheets::install()->connect($this->ws->id);
    /** Conecta de verdad: el paso por Google con esa cuenta. */
    $this->google = function (string $email = 'tienda@gmail.com'): void {
        $this->refake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.x', 'refresh_token' => 'rt', 'expires_in' => 3599, 'scope' => 'openid email '.SheetsConnection::SCOPE, 'id_token' => $this->idToken($email)]),
            'oauth2.googleapis.com/revoke' => Http::response([])]);
        $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/sheets/connect")->assertOk()->json('url');
        $this->get('/oauth/google/callback?'.http_build_query(['state' => $this->urlQuery($url)['state'], 'code' => '4/c0de']))->assertRedirectContains('estado=ok');
        $this->sheets->connect($this->ws->id);
    };
    ($this->google)();
    $this->fresh = fn (SheetLink $l): SheetLink => SheetLink::withoutWorkspaceScope()->findOrFail($l->id);
});

it('al desconectar Google deja de escribir y olvida lo pendiente; al volver con la misma cuenta sigue donde iba', function () {
    $link = $this->write($this->keep('leads', ['name', 'stage'], 30));
    $lead = $this->lead(contact: $this->person('Ana'));
    $this->write($link);
    $paused = $this->write($this->keep('contacts', ['name'], 0));
    DB::table('sheet_links')->where('id', $paused->id)->update(['status' => 'off']);
    $this->lead(contact: $this->person('Pendiente', '+573009990000', null));
    expect(DB::table('sheet_rows')->where('pending', true)->where('link_id', $link->id)->count())->toBe(1);

    $this->deleteJson("{$this->api}/sheets/connection")->assertOk();
    $this->sheets->disconnect($this->ws->id);
    expect(($this->fresh)($link)->status)->toBe('off')->and(ExportIndex::for($this->ws->id))->toBe([])->and(DB::table('sheet_rows')->where('pending', true)->count())->toBe(0);
    Mail::assertNothingSent();   // lo hizo una persona: no hay nada que avisar

    // Mientras tanto la app sigue, sin anotar nada.
    $this->changed($lead, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Mientras', '+573008880000', null));
    expect(DB::table('sheet_rows')->where('pending', true)->count())->toBe(0);

    ($this->google)();
    expect(($this->fresh)($link)->status)->toBe('on')->and(($this->fresh)($paused)->status)->toBe('off');
    Queue::assertPushed(WriteSheet::class, fn (WriteSheet $j) => $j->linkId === $link->id);
    $this->write($link);
    expect(array_map(fn (array $l): array => [$l['Nombre'], $l['Etapa']], $this->lines($link)))->toBe([['Ana', 'Cotizado'], ['Pendiente', 'Nuevo'], ['Mientras', 'Nuevo']]);
});

it('con otra cuenta, las hojas de la anterior lo dicen de una vez y al volver la primera siguen solas', function () {
    $link = $this->write($this->keep('leads', ['name'], 30));
    ($this->google)('otra@gmail.com');
    expect(($this->fresh)($link))->status->toBe('broken')->problem->toBe('gone');
    $problem = collect($this->getJson("{$this->api}/connections/alerts")->assertOk()->json('data'))->firstWhere('kind', 'sheet');
    expect($problem)->toMatchArray(['id' => $link->publicId(), 'state' => 'sheet', 'subject' => 'sheets', 'message' => 'Esta hoja es de tienda@gmail.com, la cuenta de Google que tenías antes.']);
    Mail::assertNothingSent();

    $this->lead(contact: $this->person('Ana'));
    ($this->google)('tienda@gmail.com');
    $this->write($link);
    expect(($this->fresh)($link)->status)->toBe('on')->and(array_column($this->lines($link), 'Nombre'))->toBe(['Ana']);
});

it('si Google quita el permiso, sale un solo aviso aunque sean varias hojas, y al reconectar siguen todas', function () {
    $links = [$this->keep('leads', ['name'], 30), $this->keep('contacts', ['name'], 30), $this->keep('charges', ['name'], 30)];
    $this->lead(contact: $this->person('Ana'));
    // Google sigue aceptando la cuenta pero ya no deja usar sus hojas: para la persona es lo mismo.
    $this->sheets->disconnect($this->ws->id);
    foreach ([$links[0], $links[1]] as $link) {
        expect($this->write($link))->status->toBe('broken')->problem->toBe('auth');
    }
    Mail::assertSentCount(1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->envelope()->subject === "Vuelve a conectar Google Sheets en {$this->ws->name}");
    expect(SheetsConnection::of($this->ws->id)->status)->toBe(OAuthConnection::EXPIRED)
        ->and(array_column($this->getJson("{$this->api}/connections/alerts")->json('data'), 'kind'))->toBe(['connection']);

    ($this->google)();
    foreach ($links as $link) {
        expect($this->write(($this->fresh)($link))->status)->toBe('on');
    }
    expect(array_column($this->lines($links[0]), 'Nombre'))->toBe(['Ana'])->and(array_column($this->lines($links[1]), 'Nombre'))->toBe(['Ana']);
});

it('una hoja que se borró avisa una vez, con su botón, y dos pestañas del mismo archivo son un solo aviso', function () {
    $file = $this->sheets->file('Mis ventas', ['Notas' => [['Lo mío']]]);
    $links = [$this->write($this->keep('leads', ['name'], 30, $file)), $this->write($this->keep('contacts', ['name'], 30, $file))];
    $this->lead(contact: $this->person('Ana'));
    $this->sheets->removeFile($file);
    foreach ([...$links, ...$links] as $link) {
        expect($this->write($link))->status->toBe('broken')->problem->toBe('gone');
    }
    Mail::assertSentCount(1);
    Mail::assertSent(ConnectionAlertMail::class, function (ConnectionAlertMail $m) use ($links) {
        $html = $m->render();

        return $m->envelope()->subject === "«Clientes interesados» de {$this->ws->name} dejó de guardarse en tu hoja de Google" && str_ends_with($m->url, '/conexiones?tarjeta=sheets&hoja='.$links[0]->publicId())
            && str_contains($html, 'Google ya no encuentra el archivo «Mis ventas»') && str_contains($html, 'Lo que falta no se pierde') && str_contains($html, 'Arreglarla') && ! str_contains($html, 'Detalle:');
    });
    expect(Notice::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->get()->pluck('title')->unique()->all())->toBe(['«Clientes interesados» dejó de guardarse en tu hoja de Google']);
    // En Conexiones y en Inicio se ven las dos: cada una se arregla en lo suyo.
    expect(array_column($this->getJson("{$this->api}/connections/alerts")->json('data'), 'name'))->toBe(['Clientes interesados', 'Clientes nuevos']);
});

it('lo que falta en el proyecto de Google no se le cuenta al negocio', function () {
    $link = $this->keep('leads', ['name'], 30);
    $this->lead(contact: $this->person('Ana'));
    $this->sheets->fail('setup');
    expect($this->write($link))->status->toBe('broken')->problem->toBe('setup');
    Mail::assertNothingSent();
    expect($this->getJson("{$this->api}/connections/alerts")->json('data'))->toBe([]);

    // Se activó: sigue sola, sin que nadie toque nada.
    $this->travel(20)->minutes();
    $this->artisan('igr:sheets:write')->assertSuccessful();
    Queue::assertPushed(WriteSheet::class, fn (WriteSheet $j) => $j->linkId === $link->id);
    expect($this->write($link)->status)->toBe('on')->and($this->lines($link))->toHaveCount(1);
});

it('al cambiar la moneda del negocio cambian las cifras, el título y los centavos, sin tocar el título que puso la persona', function () {
    $this->order(180000, ['total_ws' => 180000]);
    $this->order(50, ['total_ws' => 200000, 'currency' => 'USD']);
    [$sales, $leads] = [$this->write($this->keep('sales', ['value', 'charged', 'currency'], 30)), $this->keep('leads', ['name', 'value'], 30)];
    $lead = $this->lead(contact: $this->person('Ana'));
    $this->write($leads);
    $this->sheets->edit($leads->file_id, $leads->tab_id, function (array $rows): array {
        $rows[0][2] = 'Presupuesto';

        return $rows;
    });
    $this->changed($lead, ['value_ws' => 260000]);
    $this->write($leads);
    expect($this->sheet($sales)[0])->toContain('Valor en COP');

    DB::table('workspaces')->where('id', $this->ws->id)->update(['currency' => 'USD']);
    DB::table('orders')->update(['total_ws' => DB::raw('ROUND(total_ws / 4000, 2)')]);
    DB::table('leads')->update(['value_ws' => 62.5]);
    $this->ws->refresh();
    ExportEvents::currency($this->ws->id);
    [$sales, $leads] = [$this->write($sales), $this->write($leads)];

    expect($this->sheet($sales)[0])->toContain('Valor en USD')->not->toContain('Valor en COP')
        ->and(array_column($this->lines($sales), 'Valor en USD'))->toEqualCanonicalizing(['45', '50'])
        ->and($this->sheet($leads)[0][2])->toBe('Presupuesto')->and($this->lines($leads)[0]['Presupuesto'])->toBe('62.5')
        ->and(collect(($this->fresh)($leads)->columns)->firstWhere('key', 'value')['decimals'])->toBe(2)
        ->and(($this->fresh)($sales)->options)->not->toHaveKey('restyle');
});
