<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/*
 * 0.67.0, auditoría B1: dos negocios con la misma clienta y un atacante con las claves públicas de los dos. Lo que el
 * atacante escribe en un formulario de A con el correo de la clienta no cambia a la clienta de A ni toca nada de B, y el
 * navegador de la clienta en A no abre ni crea nada de ella en el chat de B.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO'])->save();
        [$site, $secret] = $this->connectedSite($ws, "tienda-{$k}.co");
        $site->forceFill(['plugin_version' => '0.1.6'])->save();
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'secret');
        $this->postSigned($site, $secret, [$this->envelope($site, 'order.paid', ['order' => $this->orderSnapshot([
            'billing' => ['email' => 'ana@ejemplo.com', 'phone' => '300 123 4567'],
        ])], ['identity' => ['anonymous_id' => "aid-ana-{$k}-000001"]])])->assertStatus(202);
    }
    $this->runWorker();
});

/** @return array{contacts: int, identities: list<string>, consents: list<string>, conversations: int} */
function pubIdTenancySnapshot(object $x): array
{
    return app(CurrentWorkspace::class)->run($x->ws, fn () => [
        'contacts' => Contact::query()->count(),
        'identities' => ContactIdentity::query()->orderBy('type')->orderBy('value')->get()->map(fn (ContactIdentity $i) => $i->type.':'.$i->value)->all(),
        'consents' => ContactConsent::query()->orderBy('channel')->get()->map(fn (ContactConsent $c) => $c->channel.':'.$c->status)->all(),
        'conversations' => Conversation::query()->count(),
    ]);
}

it('el formulario de A con el correo de la clienta no la cambia en A ni toca B', function () {
    $beforeA = pubIdTenancySnapshot($this->a);
    $beforeB = pubIdTenancySnapshot($this->b);

    $this->postSigned($this->a->site, $this->a->secret, [$this->envelope($this->a->site, 'form.submitted', [
        'form_plugin' => 'cf7', 'form_id' => '12', 'form_name' => 'Contacto', 'page_path' => '/contacto/',
        'fields' => ['email' => 'ana@ejemplo.com', 'phone' => '315 999 8877', 'first_name' => 'Atacante'],
        'consents' => ['whatsapp_marketing' => true],
    ], ['identity' => ['anonymous_id' => 'aid-atacante-0001']])])->assertStatus(202);
    $this->runWorker();

    expect(pubIdTenancySnapshot($this->a))->toBe($beforeA)
        ->and(pubIdTenancySnapshot($this->b))->toBe($beforeB);
});

it('el navegador de la clienta en A no le abre ni le crea nada en el chat de B', function () {
    $api = "/api/w/{$this->b->ws->publicId()}";
    $widget = $this->actingAs($this->b->owner)->postJson("{$api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->b->owner)->postJson("{$api}/onsite/widgets/{$widget}/activate")->assertOk();
    $beforeA = pubIdTenancySnapshot($this->a);

    $this->call('POST', '/p/'.$this->b->site->public_key.'/chat/messages', [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda-b.co', 'REMOTE_ADDR' => '181.50.9.11', 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode(['aid' => 'aid-ana-a-000001', 'widget_id' => $widget, 'chat_token' => null, 'user_token' => null,
        'client_id' => 'c-'.Str::lower((string) Str::ulid()), 'text' => 'Hola']))->assertCreated();

    expect(pubIdTenancySnapshot($this->a))->toBe($beforeA);
    app(CurrentWorkspace::class)->run($this->b->ws, function () {
        $anaB = Contact::query()->whereHas('identities', fn ($q) => $q->where('type', 'anonymous_id')->where('value', 'aid-ana-b-000001'))->sole();
        $conversation = Conversation::query()->sole();
        expect($conversation->contact_id)->not->toBe($anaB->id)
            ->and(Conversation::withoutWorkspaceScope()->where('workspace_id', $this->a->ws->id)->count())->toBe(0);
    });
});
