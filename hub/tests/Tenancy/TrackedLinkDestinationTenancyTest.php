<?php

use App\Domain\Messaging\Models\TrackedLink;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/*
 * Los enlaces rastreados (0.67.0, seguridad E12; hub/CLAUDE.md §4): el sitio conectado de otro espacio de trabajo no
 * es un destino registrado del propio. Un enlace de A hacia el dominio de B muestra la página de salida.
 */

it('el dominio de otro espacio de trabajo no cuenta como destino registrado', function () {
    $a = $this->workspaceFor($this->userWith2fa(), 'Negocio A');
    $b = $this->workspaceFor($this->userWith2fa(), 'Negocio B');
    $this->connectedSite($a, 'tienda-a.co');
    $this->connectedSite($b, 'tienda-b.co');
    $link = fn ($ws, string $url) => app(CurrentWorkspace::class)->run($ws, fn () => TrackedLink::query()->create([
        'code' => 'T'.Str::random(9), 'workspace_id' => $ws->id, 'message_id' => strtoupper((string) Str::ulid()), 'url' => $url,
    ]));

    $this->get('/c/'.$link($a, 'https://tienda-b.co/oferta')->code, ['User-Agent' => 'Mozilla/5.0'])->assertOk()->assertSee('Continuar a tienda-b.co');
    $this->get('/c/'.$link($a, 'https://tienda-a.co/oferta')->code, ['User-Agent' => 'Mozilla/5.0'])->assertStatus(302);
    $this->get('/c/'.$link($b, 'https://tienda-b.co/oferta')->code, ['User-Agent' => 'Mozilla/5.0'])->assertStatus(302);
});
