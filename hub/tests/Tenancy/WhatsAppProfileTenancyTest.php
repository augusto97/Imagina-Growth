<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/*
 * El perfil de WhatsApp Business (0.32.0, C11; hub/CLAUDE.md §4): nadie lee ni cambia el perfil, las preguntas ni la
 * foto del número de otro espacio de trabajo, ni por su URL ni por la propia. Nunca se llama a Meta con su token.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $wa = app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create([
            'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => "WhatsApp {$k}", 'status' => 'active',
            'config' => ['waba_id' => "waba-{$k}", 'phone_number_id' => "phone-{$k}", 'access_token' => "token-{$k}"],
        ]));
        $this->{$k} = compact('owner', 'ws', 'wa');
    }
});

it('no deja leer ni cambiar el perfil del número de otro espacio de trabajo', function () {
    Http::fake();
    $form = ['about' => 'Hola', 'websites' => [], 'prompts' => ['¿Precio?']];
    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $url = "/api/w/{$ws}/channels/{$this->b['wa']->publicId()}/whatsapp-profile";
        $this->actingAs($this->a['owner'])->getJson($url)->assertNotFound();
        $this->actingAs($this->a['owner'])->putJson($url, $form)->assertNotFound();
        $this->actingAs($this->a['owner'])->post("{$url}/photo", ['photo' => UploadedFile::fake()->image('a.jpg', 640, 640)], ['Accept' => 'application/json'])
            ->assertNotFound();
    }
    Http::assertNothingSent();
});
