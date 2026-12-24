<?php

use App\Domain\HelpPage\Actions\RecordHelpFeedback;
use App\Domain\HelpPage\Models\HelpFeedback;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;

/*
 * La página de ayuda (0.91.0, hub/CLAUDE.md §4): ni lo que se muestra, ni lo que la gente buscó, ni sus ajustes pasan de un negocio a otro, aunque
 * los dos tengan la misma pregunta.
 */
beforeEach(function () {
    Queue::fake();
    foreach (['a' => 'Treinta días en A', 'b' => 'Quince días en B'] as $k => $answer) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $source = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $answer): KnowledgeSource {
            HelpSettings::save($ws, ['on' => true, 'title' => "Ayuda {$k}"]);
            KnowledgeSource::query()->create(['workspace_id' => $ws->id, 'kind' => 'faq', 'title' => "¿Qué garantía da {$k}?", 'question' => "¿Qué garantía da {$k}?", 'body' => "Seis meses en {$k}.", 'status' => 'ready']);

            return KnowledgeSource::query()->create(['workspace_id' => $ws->id, 'kind' => 'faq', 'title' => '¿Puedo cambiar la talla?', 'question' => '¿Puedo cambiar la talla?', 'body' => $answer, 'status' => 'ready']);
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'source' => $source, 'api' => "/api/w/{$ws->publicId()}/agent/help-page", 'page' => "/p/{$ws->publicId()}/ayuda"];
    }
    $this->in = fn (object $k, Closure $do) => app(CurrentWorkspace::class)->run($k->ws, $do);
    $this->ua = ['User-Agent' => 'Mozilla/5.0 Chrome/130'];
});

it('nadie ve ni cambia la página de otro negocio', function () {
    $this->actingAs($this->b->owner);
    foreach (['', '/items', '/searches'] as $path) {
        $this->getJson($this->a->api.$path)->assertNotFound();
    }
    $this->putJson($this->a->api, ['on' => false])->assertNotFound();
    $this->postJson("{$this->a->api}/preview", [])->assertNotFound();
    // Con el identificador de una respuesta de A desde la página de B, no pasa nada.
    $this->putJson("{$this->b->api}/items", ['items' => [['id' => $this->a->source->publicId(), 'show' => true]]])->assertOk()->assertJsonPath('counts.on', 0)->assertJsonPath('items', []);
    $this->getJson("{$this->b->api}/items/{$this->a->source->publicId()}")->assertNotFound();
    expect($this->a->source->refresh()->public_at)->toBeNull()
        ->and(array_column($this->getJson("{$this->b->api}/items")->json('items'), 'title'))->toEqualCanonicalizing(['¿Puedo cambiar la talla?', '¿Qué garantía da b?']);
});

it('la misma dirección en dos negocios muestra a cada uno lo suyo, y lo que uno no muestra no se ve por el otro', function () {
    $this->actingAs($this->a->owner)->putJson("{$this->a->api}/items", ['items' => [['id' => $this->a->source->publicId(), 'show' => true]]])->assertOk()->assertJsonPath('counts.on', 1);
    app('auth')->forgetGuards();
    $this->withHeaders($this->ua)->get("{$this->a->page}/puedo-cambiar-la-talla")->assertOk()->assertSee('Treinta días en A')->assertSee('Negocio a');
    $this->withHeaders($this->ua)->get("{$this->b->page}/puedo-cambiar-la-talla")->assertNotFound()->assertDontSee('días en');
    $this->withHeaders($this->ua)->get("{$this->b->page}?q=talla")->assertOk()->assertDontSee('Treinta')->assertDontSee('Quince');

    $this->actingAs($this->b->owner)->putJson("{$this->b->api}/items", ['items' => [['id' => $this->b->source->publicId(), 'show' => true]]])->assertOk();
    app('auth')->forgetGuards();
    $this->withHeaders($this->ua)->get("{$this->b->page}/puedo-cambiar-la-talla")->assertOk()->assertSee('Quince días en B')->assertDontSee('Treinta');
    $this->withHeaders($this->ua)->get("{$this->a->page}?q=talla")->assertOk()->assertSee('Treinta días en A')->assertDontSee('Quince');
});

it('lo que buscaron en un negocio es de ese negocio, también al quitarlo o al contestarlo', function () {
    foreach (['a', 'b'] as $k) {
        ($this->in)($this->{$k}, fn () => app(RecordHelpFeedback::class)->missed($this->{$k}->ws, 'difusor con luces', 'alguien'));
        ($this->in)($this->{$k}, fn () => app(RecordHelpFeedback::class)->voted($this->{$k}->ws, $this->{$k}->source->publicId(), true, null, 'alguien'));
    }
    $id = $this->actingAs($this->a->owner)->getJson("{$this->a->api}/searches")->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
    $this->postJson("{$this->a->api}/searches/{$id}/answer", ['question' => '¿Tienen difusor con luces?', 'answer' => 'Sí.', 'help' => ['show' => true]])->assertCreated();
    expect($this->getJson("{$this->a->api}/searches")->json('data'))->toBe([])
        ->and($this->actingAs($this->b->owner)->getJson("{$this->b->api}/searches")->json('data.0.id'))->toBe($id)
        ->and(($this->in)($this->b, fn () => KnowledgeGap::query()->sole()->status))->toBe('open')
        ->and(($this->in)($this->b, fn () => HelpFeedback::query()->where('kind', 'yes')->sum('times')))->toEqual(1);
});
