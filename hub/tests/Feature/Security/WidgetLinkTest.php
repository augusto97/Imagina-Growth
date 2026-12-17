<?php

// 0.67.0 (seguridad, G6): el enlace de una barra es https o una ruta del sitio; nunca `//otro.com`, `/\otro.com` ni
// `javascript:` (el navegador también lo revisa: `linkUrl` de tracker/widgets/lib/dom.ts).
beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
});

it('el enlace de la barra y de la barra de la tienda solo es https o una ruta del sitio', function () {
    $cases = [
        '//evil.com' => '',
        '/\\evil.com' => '',
        'javascript:alert(1)' => '',
        'http://tienda.co/x' => '',
        '/tienda' => '/tienda',
        'https://tienda.co/x' => 'https://tienda.co/x',
    ];
    foreach (['bar', 'store_bar'] as $kind) {
        $w = $this->actingAs($this->owner)->postJson("{$this->base}/widgets", ['name' => 'Barra', 'kind' => $kind])->assertCreated()->json();
        foreach ($cases as $url => $saved) {
            $variant = $w['variants'][0];
            $variant['content'] = ['url' => $url] + $variant['content'];
            $res = $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$w['id']}", ['variants' => [$variant]])->assertOk();
            expect($res->json('variants.0.content.url'))->toBe($saved, "{$kind}: {$url}");
        }
    }
});
