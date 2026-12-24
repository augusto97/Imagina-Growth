<?php

use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/WebChatCheckFixtures.php';

/*
 * Comprobar quién es en el chat de la web (0.90.0): lo que queda escrito entra en la copia de los datos de la persona, se borra con ella y
 * los códigos viejos se limpian cada noche.
 */

beforeEach(fn () => checkSetUp($this));

/** Ana comprueba quién es y sigue en su chat; devuelve el `chat_token` con el que quedó su navegador. */
function checkProven($test): string
{
    $token = checkAsked($test);
    checkPost($test, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co', 'aid' => 'aid-visita-0001'])->assertOk();
    $test->travel(20)->seconds();

    return checkPost($test, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode(), 'client_id' => 'c-1', 'aid' => 'aid-visita-0001'])->assertOk()->json('chat_token');
}

it('la copia de sus datos dice cuándo lo comprobó y con qué correo, sin el código y sin decir si otro correo es de un cliente', function () {
    checkProven($this);
    // En su chat escribió otro correo, que no es de nadie: en la copia no se dice.
    ($this->in)(fn () => WebChatCheck::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'conversation_id' => WebChatCheck::query()->sole()->conversation_id,
        'asked_by' => 'visitor', 'channel' => 'email', 'to_bidx' => str_repeat('a', 64), 'to_mask' => 'x•••@otra.co', 'code_hash' => str_repeat('b', 64), 'send_error' => 'nobody', 'expires_at' => now()->addMinutes(10)]));

    $data = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws->fresh(), $this->ana->fresh()));
    expect($data['identity_checks'])->toHaveCount(2)
        ->and($data['identity_checks'][0])->toMatchArray(['asked_by' => 'agent', 'channel' => 'email', 'to' => 'a•••@correo.co', 'verified' => true])
        ->and($data['identity_checks'][0]['verified_at'])->toBeString()->and($data['identity_checks'][0]['valid_until'])->toBeString()
        ->and($data['identity_checks'][1])->toMatchArray(['to' => 'x•••@otra.co', 'verified' => false, 'verified_at' => null]);
    expect((string) json_encode($data))->not->toContain(checkLastCode())->not->toContain('nobody')->not->toContain(str_repeat('b', 64));
});

it('al borrar a la persona se van sus comprobaciones y su navegador ya no abre nada; las de los demás siguen', function () {
    $luis = checkPerson($this, 'Luis', 'luis@correo.co');
    $token = checkProven($this);
    // Luis tiene la tarjeta abierta en otro chat, con su código sin escribir.
    $other = checkAsked($this, 'aid-visita-0002');
    checkPost($this, 'chat/check', ['chat_token' => $other, 'to' => 'luis@correo.co', 'aid' => 'aid-visita-0002'])->assertOk();
    // Y alguien pidió un código para el correo de Ana desde otro navegador.
    $third = checkAsked($this, 'aid-visita-0003');
    checkPost($this, 'chat/check', ['chat_token' => $third, 'to' => 'ana@correo.co', 'aid' => 'aid-visita-0003'])->assertOk();
    $sealed = ($this->in)(fn () => WebChatCheck::query()->where('contact_id', $this->ana->id)->whereNull('verified_at')->sole()->id);
    expect(SecretText::open($this->ws->id, 'check:'.$sealed))->toBe('ana@correo.co');

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws->fresh(), $this->ana->fresh(), $this->owner->id));
    expect($counts['web_chat_checks'])->toBe(2)
        ->and(($this->in)(fn () => WebChatCheck::query()->pluck('contact_id')->all()))->toBe([$luis->id])
        ->and(SecretText::open($this->ws->id, 'check:'.$sealed))->toBeNull();
    checkPoll($this, $token)->assertStatus(401);

    // Su correo ya no es de nadie: se contesta lo mismo y no sale ningún código.
    $sent = count(checkMails());
    $this->travel(20)->minutes();
    $again = checkAsked($this, 'aid-visita-0004');
    checkPost($this, 'chat/check', ['chat_token' => $again, 'to' => 'ana@correo.co', 'aid' => 'aid-visita-0004'])->assertOk()->assertJsonPath('check.step', 'code');
    expect(checkMails())->toHaveCount($sent);
});

it('cada noche se van los códigos viejos; lo que alguien sí comprobó dura lo que sus mensajes', function () {
    checkProven($this);
    checkAsked($this, 'aid-visita-0002');
    $row = fn (string $mask, array $attrs) => DB::table('web_chat_checks')->insert($attrs + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id,
        'conversation_id' => strtoupper((string) Str::ulid()), 'asked_by' => 'agent', 'channel' => 'email', 'to_mask' => $mask, 'updated_at' => now()]);
    $row('viejo', ['created_at' => now()->subDays(32), 'code_hash' => str_repeat('c', 64)]);
    $row('reciente', ['created_at' => now()->subDays(29), 'code_hash' => str_repeat('d', 64)]);
    $row('comprobado', ['created_at' => now()->subDays(200), 'verified_at' => now()->subDays(200)]);
    $row('muy viejo', ['created_at' => now()->subDays(731), 'verified_at' => now()->subDays(731)]);

    $this->artisan('igr:retention:purge', ['--dry-run' => true])->expectsOutput('web_chat_checks: 1')->expectsOutput('web_chat_checks_verified: 1')->assertSuccessful();
    $this->artisan('igr:retention:purge')->expectsOutput('web_chat_checks: 1')->expectsOutput('web_chat_checks_verified: 1')->assertSuccessful();
    expect(DB::table('web_chat_checks')->whereIn('to_mask', ['viejo', 'reciente', 'comprobado', 'muy viejo'])->orderByDesc('created_at')->pluck('to_mask')->all())->toBe(['reciente', 'comprobado'])
        ->and(DB::table('web_chat_checks')->count())->toBe(4);
});
