<?php

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Las plantillas de WhatsApp dicen lo mismo aquí y en Meta (0.80.0): borrar una borra justo esa y dice la verdad si Meta
 * falla, y cuando Meta la pausa, la rechaza o la borra se enteran todos los números que la comparten.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function wtmNumber(Workspace $ws, string $phoneId, string $status = 'active'): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $phoneId, $status) {
        $account = new ChannelAccount(['workspace_id' => $ws->id, 'channel' => Channel::WhatsApp, 'provider' => 'meta_cloud', 'display_name' => "WhatsApp {$phoneId}", 'status' => $status, 'is_default' => false]);
        $account->forceFill(['external_id' => $phoneId, 'config' => ['waba_id' => '2222', 'phone_number_id' => $phoneId, 'access_token' => "EAAB-{$phoneId}"]])->save();

        return $account;
    });
}

function wtmTemplate(ChannelAccount $account, array $attributes = []): WaTemplate
{
    return app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($account->workspace_id), fn () => WaTemplate::query()->create($attributes + [
        'workspace_id' => $account->workspace_id, 'channel_account_id' => $account->id, 'name' => 'promo', 'language' => 'es', 'category' => 'MARKETING',
        'status' => 'APPROVED', 'meta_template_id' => '901', 'components' => [], 'synced_at' => now(),
    ]));
}

function wtmStatus(WaTemplate $template): ?string
{
    return WaTemplate::withoutWorkspaceScope()->whereKey($template->id)->value('status');
}

function wtmDeletes(): array
{
    return array_values(array_map(fn ($pair) => $pair[0]->url(), array_filter(Http::recorded()->all(), fn ($pair) => $pair[0]->method() === 'DELETE')));
}

it('borra en Meta justo esa plantilla, no la del otro idioma, y los números que la comparten se enteran', function () {
    $es = wtmTemplate($this->wa);
    $en = wtmTemplate($this->wa, ['language' => 'en', 'meta_template_id' => '902']);
    $twin = wtmTemplate(wtmNumber($this->ws, '1112'));
    $elsewhere = wtmTemplate(wtmNumber($this->workspaceFor($this->owner, 'Otro negocio'), '1113'));
    Http::fake(['graph.test/*' => Http::response(['success' => true])]);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/wa-templates/{$es->publicId()}")->assertOk()->assertExactJson(['ok' => true, 'meta' => true]);

    expect(wtmDeletes())->toBe(['https://graph.test/v27.0/2222/message_templates?hsm_id=901&name=promo'])
        ->and(wtmStatus($es))->toBeNull()->and(wtmStatus($en))->toBe('APPROVED')
        ->and(wtmStatus($twin))->toBe('DELETED')->and(wtmStatus($elsewhere))->toBe('DELETED');
});

it('si Meta no la borró, la plantilla sigue aquí con el motivo de Meta', function () {
    $template = wtmTemplate($this->wa);
    Http::fake(['graph.test/*' => fn (Request $r) => $r->method() === 'DELETE'
        ? Http::response(['error' => ['code' => 100, 'message' => 'Template cannot be deleted while in use']], 400)
        : Http::response(['data' => [['id' => '901', 'name' => 'promo', 'language' => 'es', 'status' => 'APPROVED']]])]);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/wa-templates/{$template->publicId()}")->assertUnprocessable()
        ->assertJsonValidationErrors(['template' => 'Meta no borró la plantilla: Template cannot be deleted while in use']);
    expect(wtmStatus($template))->toBe('APPROVED')->and(DB::table('audit_logs')->where('action', 'wa_template.deleted')->count())->toBe(0);
});

it('la que ya no estaba en Meta se quita de aquí aunque Meta responda con error', function () {
    $template = wtmTemplate($this->wa);
    Http::fake(['graph.test/*' => fn (Request $r) => $r->method() === 'DELETE'
        ? Http::response(['error' => ['code' => 100, 'message' => "Message template name doesn't exist"]], 400)
        : Http::response(['data' => [['id' => '999', 'name' => 'promo_2', 'language' => 'es', 'status' => 'APPROVED']]])]);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/wa-templates/{$template->publicId()}")->assertOk()->assertJsonPath('meta', true);
    expect(wtmStatus($template))->toBeNull();
});

it('sin el ID de Meta lo busca por nombre e idioma, y con el número desconectado solo la quita de aquí', function () {
    $template = wtmTemplate($this->wa, ['meta_template_id' => null]);
    Http::fake(['graph.test/*' => fn (Request $r) => $r->method() === 'DELETE' ? Http::response(['success' => true])
        : Http::response(['data' => [['id' => '950', 'name' => 'promo', 'language' => 'en', 'status' => 'APPROVED'], ['id' => '951', 'name' => 'promo', 'language' => 'es', 'status' => 'APPROVED']]])]);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/wa-templates/{$template->publicId()}")->assertOk();
    expect(wtmDeletes())->toBe(['https://graph.test/v27.0/2222/message_templates?hsm_id=951&name=promo']);

    $off = wtmTemplate(wtmNumber($this->ws, '1114', 'disconnected'), ['meta_template_id' => '777']);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/wa-templates/{$off->publicId()}")->assertOk()->assertJsonPath('meta', false);
    expect(wtmDeletes())->toHaveCount(1)->and(wtmStatus($off))->toBeNull();
});

it('cuando Meta pausa o rechaza una plantilla, se enteran todos los números que la comparten', function () {
    $first = wtmTemplate($this->wa);
    $second = wtmTemplate(wtmNumber($this->ws, '1112'));
    $other = wtmTemplate($this->wa, ['name' => 'aviso', 'meta_template_id' => '902']);
    $post = function (string $event, string $reason) {
        $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'message_template_status_update', 'value' => [
            'event' => $event, 'message_template_id' => 901, 'message_template_name' => 'promo', 'message_template_language' => 'es', 'reason' => $reason]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    };

    $post('PAUSED', 'NONE');
    expect([wtmStatus($first), wtmStatus($second), wtmStatus($other)])->toBe(['PAUSED', 'PAUSED', 'APPROVED']);
    $post('REJECTED', 'ABUSIVE_CONTENT');
    expect([wtmStatus($first), wtmStatus($second)])->toBe(['REJECTED', 'REJECTED'])
        ->and(WaTemplate::withoutWorkspaceScope()->whereKey($second->id)->value('rejected_reason'))->toBe('ABUSIVE_CONTENT');

    // La lista lo dice en palabras y con qué cambiar, no con el código de Meta (0.84.0).
    $listed = collect($this->actingAs($this->owner)->getJson("{$this->api}/wa-templates?account_id={$this->wa->publicId()}")->assertOk()->json('data'))->keyBy('id');
    expect($listed[$first->publicId()])->toMatchArray(['rejected_text' => 'el contenido no cumple las políticas'])
        ->and($listed[$first->publicId()]['rejected_advice'])->toStartWith('Escribe el mensaje más claro y directo')
        ->and($listed[$other->publicId()])->toMatchArray(['rejected_text' => null, 'rejected_advice' => null]);
});

it('una vez al día se ponen al día con Meta: la que ya no está queda «Ya no está en Meta» y un número que falla no frena a los demás', function () {
    $broken = wtmNumber($this->ws, '1112');
    $broken->forceFill(['config' => ['waba_id' => '3333', 'phone_number_id' => '1112', 'access_token' => 'EAAB-roto']])->save();
    $kept = wtmTemplate($broken);
    $paused = wtmTemplate($this->wa);
    $gone = wtmTemplate($this->wa, ['name' => 'vieja', 'meta_template_id' => '903']);
    $this->travel(1)->days();
    $sent = wtmTemplate($this->wa, ['name' => 'recien_enviada', 'meta_template_id' => '904', 'status' => 'PENDING']);
    $this->travel(5)->minutes();
    Http::fake([
        'graph.test/v27.0/3333/*' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']], 401),
        'graph.test/v27.0/2222/message_templates*' => Http::response(['data' => [['id' => '901', 'name' => 'promo', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'PAUSED', 'components' => []]]]),
    ]);

    $this->artisan('igr:whatsapp:templates')->expectsOutput('Números al día: 1; sin respuesta de Meta: 1')->assertSuccessful();
    expect(wtmStatus($paused))->toBe('PAUSED')->and(wtmStatus($gone))->toBe('DELETED')
        ->and(wtmStatus($sent))->toBe('PENDING')->and(wtmStatus($kept))->toBe('APPROVED');
});
