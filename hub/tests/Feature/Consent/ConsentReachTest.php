<?php

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11; cumplimiento.md §2 y §3): por canal, en número y %,
 * cómo cambia, de dónde llegan y cómo subirlo. Solo cifras: ningún dato de una persona. La fecha es fija.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
});

function reachContact(Workspace $ws, array $attrs = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('contacts')->insert($attrs + ['id' => $id, 'workspace_id' => $ws->id, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function reachConsent(Workspace $ws, string $contact, string $channel, string $status, string $source): void
{
    DB::table('contact_consents')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $contact, 'channel' => $channel,
        'purpose' => 'marketing', 'status' => $status, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function reachEvent(Workspace $ws, string $contact, string $channel, string $action, int $daysAgo): void
{
    DB::table('consent_events')->insert([
        'workspace_id' => $ws->id, 'contact_id' => $contact, 'channel' => $channel, 'purpose' => 'marketing',
        'action' => $action, 'source' => 'form:cf7:1', 'occurred_at' => now()->subDays($daysAgo), 'created_at' => now(),
    ]);
}

function reachAccount(Workspace $ws, string $channel): void
{
    DB::table('channel_accounts')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'channel' => $channel, 'provider' => $channel === 'email' ? 'ses' : 'meta_cloud',
        'display_name' => 'Cuenta', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function reach($test, $user = null): array
{
    return $test->actingAs($user ?? $test->owner)->getJson("/api/w/{$test->ws->publicId()}/consent/reach")->assertOk()->json();
}

/** Seis personas que cuentan, más una fusionada, una de la familia y una borrada que no. */
function reachWorld($test): array
{
    $ws = $test->ws;
    $c = [
        'ana' => reachContact($ws, ['phone_bidx' => 'p1', 'email_bidx' => 'e1']),
        'beto' => reachContact($ws, ['phone_bidx' => 'p2']),
        'caro' => reachContact($ws, ['phone_bidx' => 'p3', 'email_bidx' => 'e3']),
        'dani' => reachContact($ws, ['email_bidx' => 'e4']),
        'eva' => reachContact($ws),
        'fer' => reachContact($ws, ['phone_bidx' => 'p6']),
    ];
    $merged = reachContact($ws, ['phone_bidx' => 'p7', 'merged_into_id' => $c['ana']]);
    $family = reachContact($ws, ['phone_bidx' => 'p8', 'relationship' => 'personal']);
    $deleted = reachContact($ws, ['phone_bidx' => 'p9', 'deleted_at' => now()]);

    reachConsent($ws, $c['ana'], 'whatsapp', 'granted', 'form:cf7:12');
    reachConsent($ws, $c['beto'], 'whatsapp', 'granted', 'whatsapp_reply');
    reachConsent($ws, $c['caro'], 'whatsapp', 'revoked', 'unsubscribe');
    reachConsent($ws, $c['ana'], 'email', 'granted', 'checkout');
    reachConsent($ws, $c['dani'], 'email', 'pending_double_optin', 'widget:wg_1');
    foreach ([$merged, $family, $deleted] as $other) {
        reachConsent($ws, $other, 'whatsapp', 'granted', 'import');
    }

    reachEvent($ws, $c['ana'], 'whatsapp', 'granted', 5);
    reachEvent($ws, $c['beto'], 'whatsapp', 'granted', 40);
    reachEvent($ws, $c['caro'], 'whatsapp', 'granted', 50);
    reachEvent($ws, $c['caro'], 'whatsapp', 'revoked', 3);

    return $c;
}

it('cuenta por canal quién deja escribirle, en número y % de las personas que cuentan', function () {
    reachWorld($this);
    reachAccount($this->ws, 'whatsapp');
    $r = reach($this);
    $ch = collect($r['channels'])->keyBy('channel');

    // Seis personas: sin la fusionada, la de la familia ni la borrada.
    expect($r['total'])->toBe(6)
        ->and($ch['whatsapp'])->toMatchArray(['connected' => true, 'granted' => 2, 'pct' => 33.3, 'reachable' => 4, 'missing' => 1, 'pending' => 0])
        // Correo: Ana dio permiso, Dani está por confirmar y Caro tiene correo y nunca se le pidió.
        ->and($ch['email'])->toMatchArray(['connected' => false, 'granted' => 1, 'pct' => 16.7, 'reachable' => 3, 'missing' => 1, 'pending' => 1])
        ->and($ch['sms'])->toMatchArray(['granted' => 0, 'pct' => 0, 'reachable' => 4, 'missing' => 4]);
});

it('dice cómo cambia: altas y bajas de 30 días y ocho semanas', function () {
    reachWorld($this);
    $wa = collect(reach($this)['channels'])->firstWhere('channel', 'whatsapp');

    expect($wa['granted_30d'])->toBe(1)->and($wa['revoked_30d'])->toBe(1)
        ->and($wa['weeks'])->toHaveCount(8)
        ->and($wa['weeks'][7])->toBe(['from' => '2026-12-06', 'granted' => 1, 'revoked' => 1])
        ->and($wa['weeks'][2])->toMatchArray(['granted' => 1, 'revoked' => 0])
        ->and($wa['weeks'][0])->toMatchArray(['granted' => 1, 'revoked' => 0])
        ->and(array_sum(array_column($wa['weeks'], 'granted')))->toBe(3);
});

it('dice de dónde llegan los permisos, por familia de origen', function () {
    reachWorld($this);
    $ch = collect(reach($this)['channels'])->keyBy('channel');

    expect($ch['whatsapp']['sources'])->toBe([['source' => 'form', 'n' => 1], ['source' => 'whatsapp', 'n' => 1]])
        ->and($ch['email']['sources'])->toBe([['source' => 'checkout', 'n' => 1]]);
});

it('sugiere cómo subirlo según lo que falta, de lo que más mueve a lo que menos', function () {
    reachWorld($this);
    reachAccount($this->ws, 'whatsapp');
    DB::table('sites')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'platform' => 'woocommerce',
        'url' => 'https://tienda.test', 'host' => 'tienda.test', 'public_key' => 'pk_reach', 'secret' => 'x', 'status' => 'connected',
        'created_at' => now(), 'updated_at' => now()]);

    expect(array_column(reach($this)['tips'], 'key'))->toBe(['ask_in_chat', 'capture_widget', 'whatsapp_link'])
        ->and(reach($this)['tips'][0])->toBe(['key' => 'ask_in_chat', 'channel' => 'whatsapp', 'n' => 1]);

    // Con un popup activo, un QR y una lista importada, queda conectar el correo (hay permisos sin canal).
    DB::table('onsite_widgets')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'name' => 'Popup',
        'kind' => 'popup', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('whatsapp_links')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'name' => 'QR',
        'code' => 'QR1', 'message' => 'Hola', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    reachConsent($this->ws, reachContact($this->ws), 'whatsapp', 'granted', 'import');

    expect(array_column(reach($this)['tips'], 'key'))->toBe(['ask_in_chat', 'connect_email']);
});

it('lo ve cualquiera del equipo y no trae datos de las personas', function () {
    reachWorld($this);
    DB::table('contacts')->where('workspace_id', $this->ws->id)->update(['email' => 'secreto@cliente.co']);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);

    $res = $this->actingAs($viewer)->getJson("/api/w/{$this->ws->publicId()}/consent/reach")->assertOk();
    expect($res->getContent())->not->toContain('secreto@cliente.co')->not->toContain('p1')->not->toContain('e1');
});
