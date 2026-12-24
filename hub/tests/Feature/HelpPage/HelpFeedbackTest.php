<?php

use App\Domain\HelpPage\Actions\RecordHelpFeedback;
use App\Domain\HelpPage\Models\HelpFeedback;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/HelpFixtures.php';

/*
 * Lo que la gente buscó y no encontró, y «¿Te sirvió?» (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): sin nada de la persona, sin repetir y sin llenar
 * «Lo que le falta saber» de ruido.
 */

beforeEach(function () {
    hlpSetup($this);
    $this->k = hlpKnowledge($this);
    hlpShow($this, $this->k->size, $this->k->ship);
    hlpOn($this);
});

/** Busca como otra persona cada vez (cada una con su dirección). */
function hlpSearch($test, string $query, int $person = 1, array $headers = [])
{
    app('auth')->forgetGuards();

    return $test->withServerVariables(['REMOTE_ADDR' => "190.0.{$person}.10"])->withHeaders($headers + ['User-Agent' => 'Mozilla/5.0 (iPhone) Safari/605'])->get($test->page.'?q='.rawurlencode($query));
}

function hlpVote($test, string $slug, array $body, int $person = 1, array $headers = [], string $query = '')
{
    app('auth')->forgetGuards();

    return $test->withServerVariables(['REMOTE_ADDR' => "190.0.{$person}.10"])->withHeaders($headers + ['User-Agent' => 'Mozilla/5.0 (iPhone) Safari/605', 'Origin' => 'http://localhost'])->post("{$test->page}/{$slug}/sirvio{$query}", $body);
}

function hlpMissed($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/searches")->assertOk()->json('data');
}

it('junta las búsquedas iguales que no encontraron nada y las deja en «Lo que le falta saber»', function () {
    hlpSearch($this, 'garantía del difusor', 1);
    hlpSearch($this, 'Garantia de difusores', 2);
    hlpSearch($this, 'difusor garantía', 3);
    // La misma persona recargando no suma.
    hlpSearch($this, 'garantía del difusor', 1);
    $missed = hlpMissed($this);
    expect($missed)->toHaveCount(1)->and($missed[0])->toMatchArray(['times' => 3, 'known' => null]);
    expect(hlpIn($this, fn () => KnowledgeGap::query()->where('status', 'open')->count()))->toBeGreaterThanOrEqual(1);
    // Lo que sí encuentra algo no se anota.
    hlpSearch($this, 'cambio de talla', 4);
    expect(hlpMissed($this))->toHaveCount(1);
});

it('lo que el agente ya sabe y no está a la vista lo dice, y no es algo que le falte saber', function () {
    hlpSearch($this, 'cuidar la vela');
    expect(hlpMissed($this)[0])->toMatchArray(['query' => 'cuidar la vela', 'known' => ['id' => $this->k->care->publicId(), 'title' => 'Cómo cuidar tu vela']])
        ->and(hlpIn($this, fn () => KnowledgeGap::query()->count()))->toBe(0);
    hlpShow($this, $this->k->care);
    expect(hlpMissed($this))->toBe([]);
});

it('no llena la lista de ruido: ni una palabra suelta de una sola persona, ni códigos, ni direcciones', function () {
    hlpSearch($this, 'difusor', 1);
    expect(hlpIn($this, fn () => KnowledgeGap::query()->count()))->toBe(0);
    hlpSearch($this, 'difusores', 2);
    expect(hlpIn($this, fn () => KnowledgeGap::query()->count()))->toBe(1);
    foreach (['?', '12345', 'https://otra.co/x', 'de la', '<b>', str_repeat('a', 60), '🙂'] as $i => $junk) {
        hlpSearch($this, $junk, 10 + $i)->assertOk();
    }
    expect(array_column(hlpMissed($this), 'times'))->toBe([2]);
});

it('no guarda nada de la persona: ni su correo, ni su teléfono, ni desde dónde escribió', function () {
    hlpSearch($this, 'pedido perdido marta@gmail.com 300 555 1234');
    $row = DB::table('help_feedback')->sole();
    expect($row->query)->not->toContain('pedido')
        ->and(hlpIn($this, fn () => HelpFeedback::query()->sole()->query))->toBe('pedido perdido [correo] [teléfono]')
        ->and(json_encode($row))->not->toContain('190.0.1');
});

it('tiene topes por día', function () {
    hlpIn($this, function () {
        $feedback = app(RecordHelpFeedback::class);
        for ($i = 0; $i < RecordHelpFeedback::ROWS_PER_DAY + 30; $i++) {
            $feedback->missed($this->ws, 'difusor modelo '.chr(97 + intdiv($i, 26)).chr(97 + $i % 26).'zz', "p{$i}");
        }
    });
    expect(hlpIn($this, fn () => HelpFeedback::query()->count()))->toBe(RecordHelpFeedback::ROWS_PER_DAY)
        ->and(hlpIn($this, fn () => KnowledgeGap::query()->count()))->toBe(RecordHelpFeedback::GAPS_PER_DAY);
});

it('no cuentan los robots, las vistas previas de un enlace ni lo que el navegador carga por adelantado', function () {
    hlpSearch($this, 'garantía del difusor', 1, ['User-Agent' => 'Googlebot/2.1']);
    hlpSearch($this, 'garantía del difusor', 2, ['User-Agent' => 'WhatsApp/2.24']);
    hlpSearch($this, 'garantía del difusor', 3, ['Sec-Purpose' => 'prefetch;prerender']);
    hlpVote($this, 'puedo-cambiar-la-talla', ['r' => 'no', 'website' => 'x'], 4)->assertStatus(303);
    hlpVote($this, 'puedo-cambiar-la-talla', ['r' => 'no'], 5, ['Origin' => 'https://otra.co'])->assertStatus(303);
    hlpVote($this, 'puedo-cambiar-la-talla', ['r' => 'no'], 6, ['User-Agent' => 'curl/8'])->assertStatus(303);
    expect(HelpFeedback::withoutWorkspaceScope()->count())->toBe(0);
});

it('«¿Te sirvió?» se cuenta una vez al día por persona, y un «No» pregunta qué faltó y da por dónde seguir', function () {
    $slug = 'puedo-cambiar-la-talla';
    hlpVote($this, $slug, ['r' => 'si'], 1)->assertStatus(303)->assertRedirect("{$this->page}/{$slug}?r=si#te-sirvio");
    hlpVote($this, $slug, ['r' => 'si'], 1);
    hlpVote($this, $slug, ['r' => 'si'], 2);
    hlpVisit($this, "/{$slug}?r=si")->assertOk()->assertSee('¡Qué bueno! Gracias por decirnos.')->assertDontSee('¿Te sirvió esta respuesta?');

    hlpVote($this, $slug, ['r' => 'no'], 3, query: '?q=cambio%20sin%20factura')->assertRedirect("{$this->page}/{$slug}?q=cambio%20sin%20factura&r=no#te-sirvio");
    hlpVote($this, $slug, ['falta' => 'Cómo cambio sin la factura, soy marta@gmail.com'], 3)->assertRedirect("{$this->page}/{$slug}?r=gracias#te-sirvio");
    hlpVisit($this, "/{$slug}?r=no")->assertOk()->assertSee('¿Qué te faltó?')->assertSee('name="falta"', false);
    hlpVisit($this, "/{$slug}?r=gracias")->assertOk()->assertSee('Gracias. Lo vamos a tener en cuenta.');

    $item = collect($this->actingAs($this->owner)->getJson("{$this->api}/items")->json('items'))->firstWhere('id', $this->k->size->publicId());
    expect($item['votes'])->toMatchArray(['yes' => 2, 'no' => 1])->and($item['votes']['wanted'])->toEqualCanonicalizing(['Cómo cambio sin la factura, soy [correo]', 'cambio sin factura']);
    expect(hlpIn($this, fn () => KnowledgeGap::query()->pluck('question')->all()))->toContain('Cómo cambio sin la factura, soy [correo]');
});

it('se contesta desde la lista: el agente lo aprende, queda en la página y la búsqueda sale de la lista', function () {
    hlpSearch($this, 'garantía del difusor', 1);
    $id = hlpMissed($this)[0]['id'];
    $body = ['question' => '¿Qué garantía tiene el difusor?', 'answer' => 'Tiene seis meses.', 'help' => ['show' => true, 'topic' => 'cambios']];
    $this->postJson("{$this->api}/searches/{$id}/answer", ['answer' => ''] + $body)->assertStatus(422);
    $source = $this->postJson("{$this->api}/searches/{$id}/answer", $body)->assertCreated()->json('source');
    expect($source['help'])->toMatchArray(['state' => 'on', 'topic' => 'cambios'])->and(hlpMissed($this))->toBe([]);
    $gap = hlpIn($this, fn () => KnowledgeGap::query()->sole());
    expect($gap->status)->toBe('answered')->and(KnowledgeSource::ID_PREFIX.'_'.$gap->source_id)->toBe($source['id']);
    hlpSearch($this, 'garantía del difusor', 2)->assertOk()->assertSee('¿Qué garantía tiene el difusor?');
});

it('contestarla puede reemplazar lo que decía otra cosa, y queda en su lugar en la página', function () {
    $address = hlpIn($this, fn () => $this->k->size->refresh()->public_slug);
    hlpSearch($this, 'garantía del difusor', 1);
    $id = hlpMissed($this)[0]['id'];
    $source = $this->postJson("{$this->api}/searches/{$id}/answer", ['question' => '¿Qué garantía tiene el difusor?', 'answer' => 'Tiene seis meses.', 'help' => ['show' => true], 'replaces' => [$this->k->size->publicId()]])->assertCreated()->json('source');
    expect(hlpIn($this, fn () => KnowledgeSource::query()->whereKey($this->k->size->id)->exists()))->toBeFalse()
        ->and($address)->not->toBeNull()->and($source['help']['url'])->toEndWith('/'.$address);
});

it('descartar una la quita aunque la vuelvan a buscar', function () {
    hlpSearch($this, 'garantía del difusor', 1);
    $id = hlpMissed($this)[0]['id'];
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("{$this->api}/searches/{$id}/dismiss")->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/searches/{$id}/dismiss")->assertOk();
    expect(hlpMissed($this))->toBe([]);
    $this->travel(2)->days();
    hlpSearch($this, 'garantia difusor', 2);
    expect(hlpMissed($this))->toBe([]);
    $this->postJson("{$this->api}/searches/".str_repeat('a', 40).'/dismiss')->assertNotFound();
});
