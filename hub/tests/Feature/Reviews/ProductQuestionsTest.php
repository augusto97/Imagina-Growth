<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Reviews\Jobs\SyncProductQaToSite;
use App\Domain\Reviews\Models\ProductQuestion;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Reviews\Support\ProductQaPolish;
use App\Domain\Reviews\Support\ReviewSettings;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * Preguntas y respuestas de la ficha (0.56.0, modulos.md M15): se guardan desde el chat o a mano, se publican, se
 * ordenan y se esconden en Reseñas → Preguntas; cada cambio de la lista publicada manda `product.qa.set` con la lista
 * completa (solo a un plugin 0.1.19 o más nuevo), `product_qa` en /v1/s/config, «Pulir con IA» sin datos personales
 * ni precios, el agente las lee y borrar el contacto deja la pregunta sin el chat.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    $this->site->forceFill(['plugin_version' => PluginRelease::PRODUCT_QA])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/reviews/questions";
    $this->commands = [];
    $this->siteStatus = 200;
    Http::fake(['tienda.co/*' => function (Request $request) {
        $this->commands[] = ['command' => $request['command'], 'args' => $request['args']];
        if ($this->siteStatus !== 200) {
            $code = $this->siteStatus === 403 ? 'command_disabled' : 'not_found';

            return Http::response(['ok' => false, 'error' => ['code' => $code, 'message' => 'No existe']], $this->siteStatus);
        }

        return Http::response(['ok' => true, 'data' => ['product_id' => $request['args']['product_id'] ?? null, 'count' => count($request['args']['items'] ?? [])]]);
    }]);
    $this->p88 = $this->reviewsInWs(fn () => Product::query()->where('external_id', '88')->firstOrFail());
});

function pqaSets($test): array
{
    return array_values(array_filter($test->commands, fn ($c) => $c['command'] === 'product.qa.set'));
}

function pqaCreate($test, array $body, $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson($test->api, $body + ['product_id' => $test->p88->publicId()]);
}

/** Un chat de WhatsApp con un mensaje recibido. */
function pqaChat($test): array
{
    return $test->reviewsInWs(function () use ($test) {
        $account = ChannelAccount::query()->create(['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]);
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Luis']);
        $chat = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'last_message_at' => now()]);
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id,
            'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbound',
            'status' => 'received', 'payload' => ['type' => 'text', 'text' => '¿Sirve para exteriores? Soy Luis, mi cel es 3001234567']]);

        return [$contact, $chat, $message];
    });
}

it('a mano: el borrador no sale; publicar, ordenar, esconder y borrar mandan la lista completa a la ficha', function () {
    $draft = pqaCreate($this, ['question' => '¿Cuánto rinde?', 'answer' => 'Unos 40 m² por galón a dos manos.'])->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('source', 'manual')->assertJsonPath('position', 1)->json();
    expect(pqaSets($this))->toBe([]);

    $first = pqaCreate($this, ['question' => '<b>¿Sirve para exteriores?</b>', 'answer' => "Sí, resiste lluvia y sol.\n\n\n\nSeca en 2 horas.", 'status' => 'published'])
        ->assertCreated()->assertJsonPath('question', '¿Sirve para exteriores?')->assertJsonPath('answer', "Sí, resiste lluvia y sol.\n\nSeca en 2 horas.")->json();
    $sets = pqaSets($this);
    expect($sets)->toHaveCount(1)
        ->and($sets[0]['args'])->toBe(['product_id' => '88', 'items' => [['id' => $first['id'], 'q' => '¿Sirve para exteriores?', 'a' => "Sí, resiste lluvia y sol.\n\nSeca en 2 horas."]]]);

    // Publicar el borrador: van las dos en su orden.
    $this->actingAs($this->owner)->putJson($this->api.'/'.$draft['id'], ['status' => 'published'])->assertOk();
    expect(array_column(pqaSets($this)[1]['args']['items'], 'id'))->toBe([$draft['id'], $first['id']]);

    // Ordenar.
    $this->actingAs($this->owner)->postJson($this->api.'/reorder', ['product_id' => $this->p88->publicId(), 'ids' => [$first['id'], $draft['id']]])->assertOk()
        ->assertJsonPath('data.0.id', $first['id'])->assertJsonPath('data.1.position', 2);
    expect(array_column(pqaSets($this)[2]['args']['items'], 'id'))->toBe([$first['id'], $draft['id']]);

    // Esconder: sale de la ficha.
    $this->actingAs($this->owner)->putJson($this->api.'/'.$first['id'], ['status' => 'hidden'])->assertOk()->assertJsonPath('status', 'hidden');
    expect(array_column(pqaSets($this)[3]['args']['items'], 'id'))->toBe([$draft['id']]);

    // Editar una escondida no cambia la ficha; borrar la última publicada deja la lista vacía.
    $this->actingAs($this->owner)->putJson($this->api.'/'.$first['id'], ['answer' => 'Sí.'])->assertOk();
    expect(pqaSets($this))->toHaveCount(4);
    $this->actingAs($this->owner)->deleteJson($this->api.'/'.$draft['id'])->assertOk();
    expect(pqaSets($this)[4]['args'])->toBe(['product_id' => '88', 'items' => []]);

    $list = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.product'))->toMatchArray(['id' => $this->p88->publicId(), 'name' => 'Pintura Azul 1 galón'])
        ->and($list->json('data.0.published'))->toBe(0)
        ->and($list->json('meta'))->toMatchArray(['enabled' => true, 'limits' => ['items' => 30, 'question' => 300, 'answer' => 1000]])
        ->and($list->json('meta.plugin.old_sites'))->toBe([]);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'like', 'reviews.question_%')->pluck('action')->all())
        ->toBe(['reviews.question_published', 'reviews.question_published', 'reviews.question_deleted']);
});

it('valida: largo, respuesta para publicar y hasta 30 publicadas por ficha', function () {
    pqaCreate($this, ['question' => str_repeat('a', 301)])->assertUnprocessable()->assertJsonValidationErrors('question');
    pqaCreate($this, ['question' => '¿Hay en blanco?', 'answer' => str_repeat('b', 1001)])->assertUnprocessable()->assertJsonValidationErrors('answer');
    pqaCreate($this, ['question' => '¿Hay en blanco?', 'status' => 'published'])->assertUnprocessable()->assertJsonValidationErrors('answer');
    pqaCreate($this, ['question' => '<p></p>'])->assertUnprocessable()->assertJsonValidationErrors('question');
    $this->actingAs($this->owner)->postJson($this->api, ['product_id' => 'prd_'.str_repeat('0', 26), 'question' => '¿Hola?'])->assertNotFound();

    $this->reviewsInWs(function () {
        foreach (range(1, ProductQa::MAX_ITEMS) as $i) {
            ProductQuestion::query()->create(['site_id' => $this->site->id, 'product_id' => $this->p88->id, 'question' => "¿Pregunta {$i}?", 'answer' => 'Sí.', 'status' => 'published', 'position' => $i]);
        }
    });
    pqaCreate($this, ['question' => '¿Una más?', 'answer' => 'No.', 'status' => 'published'])->assertUnprocessable()->assertJsonValidationErrors('status');
    expect(ProductQa::published($this->p88->id))->toHaveCount(30);
});

it('un plugin anterior a la 0.1.19 no recibe el comando y la pantalla avisa; al actualizarse recibe lo publicado', function () {
    $this->site->forceFill(['plugin_version' => '0.1.18'])->save();
    $q = pqaCreate($this, ['question' => '¿Sirve para exteriores?', 'answer' => 'Sí.', 'status' => 'published'])->assertCreated()->json();
    expect(pqaSets($this))->toBe([]);
    $this->actingAs($this->owner)->getJson($this->api)->assertOk()
        ->assertJsonPath('meta.plugin.version', '0.1.19')->assertJsonPath('meta.plugin.old_sites.0.plugin_version', '0.1.18');
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/reviews/settings")->assertOk()
        ->assertJsonPath('options.qa.published', 1)->assertJsonPath('options.qa.plugin.old_sites.0.id', $this->site->publicId());

    // El latido con la versión nueva: la ficha recibe su lista.
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'site.heartbeat', ['plugin_version' => '0.1.19', 'wp_version' => '6.7', 'php_version' => '8.3', 'outbox_pending' => 0, 'outbox_dead' => 0])])->assertSuccessful();
    $this->runWorker();
    expect(pqaSets($this))->toHaveCount(1)->and(pqaSets($this)[0]['args']['items'][0]['id'])->toBe($q['id']);
});

it('un rechazo del sitio que no se arregla reintentando no se reintenta', function () {
    $this->siteStatus = 404;
    pqaCreate($this, ['question' => '¿Sirve para exteriores?', 'answer' => 'Sí.', 'status' => 'published'])->assertCreated();
    expect(pqaSets($this))->toHaveCount(1);
    $job = new SyncProductQaToSite($this->ws->id, $this->p88->id);
    expect($job->uniqueId())->toBe($this->p88->id)->and($job->tries)->toBe(6);
});

it('un comando apagado en el plugin no se reintenta (0.67.0, G5)', function () {
    $this->siteStatus = 403;
    pqaCreate($this, ['question' => '¿Sirve para exteriores?', 'answer' => 'Sí.', 'status' => 'published'])->assertCreated();
    expect(pqaSets($this))->toHaveCount(1);
    // El trabajo terminó sin lanzar (en la cola síncrona, una excepción haría fallar la petición o el trabajo).
    (new SyncProductQaToSite($this->ws->id, $this->p88->id))->handle(app(SendSiteCommand::class));
    expect(pqaSets($this))->toHaveCount(2);
});

it('desde el chat: guarda de qué chat y mensaje salió; borrar el contacto deja la pregunta sin el chat', function () {
    [$contact, $chat, $message] = pqaChat($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->reviewsInWs(fn () => $chat->forceFill(['assignee_id' => $agent->id])->save());

    // Quien atiende el chat guarda el borrador; publicar es de marketing.
    $saved = pqaCreate($this, ['question' => '¿Sirve para exteriores?', 'answer' => 'Sí, resiste lluvia y sol.', 'conversation_id' => $chat->publicId(), 'message_id' => $message->publicId()], $agent)
        ->assertCreated()->assertJsonPath('source', 'chat')->assertJsonPath('conversation_id', $chat->publicId())->json();
    pqaCreate($this, ['question' => '¿Y adentro?', 'answer' => 'También.', 'status' => 'published'], $agent)->assertForbidden();
    $this->actingAs($agent)->putJson($this->api.'/'.$saved['id'], ['status' => 'published'])->assertForbidden();
    // Un mensaje que no es de ese chat no sirve.
    pqaCreate($this, ['question' => '¿Hola?', 'conversation_id' => $chat->publicId(), 'message_id' => 'msg_'.str_repeat('0', 26)], $agent)->assertUnprocessable();
    $this->actingAs($agent)->getJson($this->api.'/products?q=pintura')->assertOk()->assertJsonPath('data.0.id', $this->p88->publicId());
    // «Pulir con IA» también es de quien atiende el chat.
    FakeAiGateway::install()->replyJson(['pregunta' => '¿Sirve para exteriores?', 'respuesta' => 'Sí, resiste lluvia y sol.']);
    $this->actingAs($agent)->postJson($this->api.'/polish', ['question' => '¿Sirve para exteriores?', 'answer' => 'Sí, resiste lluvia y sol.'])->assertOk();

    $this->reviewsInWs(fn () => app(DeleteContactData::class)->handle($this->ws, $contact));
    $row = $this->reviewsInWs(fn () => ProductQuestion::query()->sole());
    expect($row->question)->toBe('¿Sirve para exteriores?')->and($row->conversation_id)->toBeNull()->and($row->message_id)->toBeNull()
        ->and($row->source)->toBe('chat');
});

it('quien solo mira ve la lista pero no guarda', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->api)->assertOk();
    pqaCreate($this, ['question' => '¿Hola?'], $viewer)->assertForbidden();
});

it('«Pulir con IA» la deja para la ficha sin datos personales ni precios', function () {
    $ai = FakeAiGateway::install()
        ->replyJson(['pregunta' => '¿Sirve para exteriores?', 'respuesta' => 'Sí. Cuesta $85.000 el galón.'])
        ->replyJson(['pregunta' => '¿Sirve para exteriores?', 'respuesta' => 'Sí, resiste lluvia y sol.']);
    $this->actingAs($this->owner)->postJson($this->api.'/polish', [
        'question' => '¿Sirve para exteriores? Soy Luis, mi cel es 3001234567',
        'answer' => 'Hola Luis, sí, resiste lluvia y sol. Cuesta $85.000 el galón. Tu pedido 10683 sale hoy.',
        'product_id' => $this->p88->publicId(),
    ])->assertOk()->assertExactJson(['question' => '¿Sirve para exteriores?', 'answer' => 'Sí, resiste lluvia y sol.']);
    expect($ai->requests)->toHaveCount(2);
    $request = $ai->requests[0]['request'];
    expect($request->feature)->toBe(ProductQaPolish::FEATURE)
        ->and((string) $request->messages[0]['content'])->not->toContain('3001234567')->toContain('Pintura Azul 1 galón');

    $polish = app(ProductQaPolish::class);
    $facts = ['¿Sirve? Tu pedido 10683', 'Sí'];
    expect($polish->problems(['question' => '¿Sirve?', 'answer' => 'Tu pedido 10683 ya salió.'], $facts, true))->not->toBe([])
        ->and($polish->problems(['question' => '¿Sirve?', 'answer' => 'Escribe a ana@ejemplo.com'], $facts, true))->not->toBe([])
        ->and($polish->problems(['question' => '¿Sirve?', 'answer' => 'Vale 85.000 pesos'], ['85.000'], true))->not->toBe([])
        ->and($polish->problems(['question' => '¿Sirve?', 'answer' => 'Rinde 40 m²'], $facts, true))->not->toBe([])
        ->and($polish->problems(['question' => '¿Sirve?', 'answer' => ''], $facts, true))->not->toBe([])
        ->and($polish->problems(['question' => '¿Sirve?', 'answer' => 'Sí, en exteriores.'], $facts, true))->toBe([]);

    // Sin IA lo dice en palabras, nunca con el código del motivo (0.86.0).
    $ai->failWith('budget');
    $this->actingAs($this->owner)->postJson($this->api.'/polish', ['question' => '¿Hola?'])->assertStatus(503)
        ->assertExactJson(['message' => 'Se alcanzó el tope de gasto en IA de este mes. Puedes seguir a mano.', 'reason' => 'budget']);
    $ai->enabled = false;
    $this->actingAs($this->owner)->postJson($this->api.'/polish', ['question' => '¿Hola?'])->assertStatus(503)
        ->assertExactJson(['message' => 'La IA no está activa en este negocio. Edítala a mano.', 'reason' => 'disabled']);
});

it('/v1/s/config dice `product_qa` según los ajustes y el agente lee las publicadas del producto', function () {
    $config = fn () => $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk()->json('onsite.product_qa');
    expect($config())->toBeTrue();

    pqaCreate($this, ['question' => '¿Sirve para exteriores?', 'answer' => 'Sí, resiste lluvia y sol.', 'status' => 'published'])->assertCreated();
    pqaCreate($this, ['question' => '¿Borrador?', 'answer' => 'No sale.'])->assertCreated();
    $tools = $this->reviewsInWs(fn () => collect(app(AgentToolbox::class)->for(new AgentRun($this->ws, AgentSettings::current($this->ws->id), $this->site, null, null, true)))->keyBy('name')->all());
    $found = $this->reviewsInWs(fn () => ($tools['search_products']->handler)(['query' => 'pintura azul']));
    expect($found['products'][0]['product_id'])->toBe('88')
        ->and($found['products'][0]['faq'])->toBe([['pregunta' => '¿Sirve para exteriores?', 'respuesta' => 'Sí, resiste lluvia y sol.']]);

    // Apagada en los ajustes: la ficha no las muestra y el agente no las lee.
    ReviewSettings::save($this->ws, array_replace_recursive(ReviewSettings::for($this->ws), ['qa' => ['enabled' => false]]));
    expect($config())->toBeFalse();
    $found = $this->reviewsInWs(fn () => ($tools['search_products']->handler)(['query' => 'pintura azul']));
    expect($found['products'][0])->not->toHaveKey('faq');
});
