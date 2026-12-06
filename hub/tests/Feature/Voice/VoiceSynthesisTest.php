<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Inbox\Understanding\Testing\FakeVoiceSynthesizer;
use App\Domain\Inbox\Understanding\Voice\ApiSynthesizer;
use App\Domain\Inbox\Understanding\Voice\AudioDuration;
use App\Domain\Inbox\Understanding\Voice\ConfiguredSynthesizer;
use App\Domain\Inbox\Understanding\Voice\LocalSynthesizer;
use App\Domain\Inbox\Understanding\Voice\SynthesisFailed;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesis;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/* Voz del agente en el hub (0.24.0, docs/diseno/voz.md §3.1 y §3.2): el motor local, el externo, sus fallas y ajustes. */

beforeEach(function () {
    config(['igr-predictions.ml.url' => 'http://ml.test', 'igr-predictions.ml.token' => 'tok', 'igr-ai.voice.engine' => 'local',
        'igr-ai.voice.default' => 'aldo', 'igr.webhooks.allow_private_urls' => true]);
});

function voiceVoices(array $overrides = []): array
{
    return array_replace([
        'engine' => 'piper', 'available' => true, 'default' => 'aldo',
        'voices' => [
            ['key' => 'aldo', 'name' => 'Aldo', 'accent' => 'MX', 'gender' => 'male', 'state' => 'ready', 'error' => null, 'cached' => true,
                'license' => ['model' => 'MIT', 'data' => 'Unlicense', 'base' => 'CC0-1.0'], 'attribution' => 'Aldo', 'size' => 63221984],
            ['key' => 'elena', 'name' => 'Elena', 'accent' => 'ES', 'gender' => 'female', 'state' => 'loading', 'error' => null, 'cached' => false,
                'license' => ['model' => 'MIT', 'data' => 'CC-BY-3.0', 'base' => 'CC-BY-4.0'], 'attribution' => 'Sharvard', 'size' => 76753841],
        ],
    ], $overrides);
}

it('genera la voz en el servicio de ML con su token y lee la duración y la voz', function () {
    Http::fake(['ml.test/v1/speak' => Http::response('OggS-audio', 200, ['Content-Type' => 'audio/ogg', 'X-Igr-Seconds' => '3.2', 'X-Igr-Voice' => 'elena'])]);
    $audio = app(LocalSynthesizer::class)->synthesize('Hola, ¿en qué te ayudo?', 'elena', 1.5, 'ogg_opus');

    expect($audio->bytes)->toBe('OggS-audio')->and($audio->mime)->toBe('audio/ogg')->and($audio->seconds)->toBe(3.2)
        ->and($audio->voice)->toBe('elena')->and($audio->engine)->toBe('local')->and($audio->extension())->toBe('ogg');
    Http::assertSent(fn (Request $r) => $r->url() === 'http://ml.test/v1/speak' && $r->header('X-IGR-ML-Token') === ['tok']
        // La velocidad se recorta a lo que admite el servicio.
        && $r['text'] === 'Hola, ¿en qué te ayudo?' && $r['voice'] === 'elena' && $r['speed'] === 1.25 && $r['format'] === 'ogg_opus');
});

it('sin voz elegida usa la de la plataforma y, si el servicio ya no la tiene, la suya', function () {
    Http::fake(['ml.test/v1/speak' => Http::sequence()
        ->push(['detail' => ['reason' => 'unknown_voice']], 422)
        ->push('audio', 200, ['Content-Type' => 'audio/mp4', 'X-Igr-Seconds' => '1.0', 'X-Igr-Voice' => 'aldo'])]);
    config(['igr-ai.voice.default' => 'vieja']);
    $audio = app(LocalSynthesizer::class)->synthesize('Hola', '', 1.0, 'm4a');

    expect($audio->voice)->toBe('aldo')->and($audio->mime)->toBe('audio/mp4');
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]['voice'])->all();
    expect($sent)->toBe(['vieja', '']);
});

it('dice por qué no hubo voz: apagado, descargando, tiempo vencido, error', function () {
    $reason = function (): string {
        try {
            app(VoiceSynthesizer::class)->synthesize('Hola', 'aldo', 1.0, 'ogg_opus');
        } catch (SynthesisFailed $e) {
            return $e->reason;
        }

        return 'ok';
    };
    config(['igr-ai.voice.engine' => 'off']);
    expect($reason())->toBe('unavailable');

    config(['igr-ai.voice.engine' => 'local', 'igr-predictions.ml.token' => '']);
    expect($reason())->toBe('unavailable');
    config(['igr-predictions.ml.token' => 'tok']);

    $response = Http::response(['detail' => ['reason' => 'loading', 'status' => 'loading']], 503);
    Http::fake(['ml.test/v1/speak' => function () use (&$response) {
        return is_callable($response) ? $response() : $response;
    }]);
    expect($reason())->toBe('unavailable');
    $response = Http::response(['detail' => ['reason' => 'timeout']], 504);
    expect($reason())->toBe('timeout');
    $response = Http::response(['detail' => ['reason' => 'error']], 500);
    expect($reason())->toBe('error');
    $response = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 20001 milliseconds');
    expect($reason())->toBe('timeout');
    $response = fn () => throw new ConnectionException('cURL error 7: Failed to connect');
    expect($reason())->toBe('unavailable');
});

it('el catálogo del servicio dice las voces, su estado y el de la voz de la plataforma', function () {
    $voices = Http::response(voiceVoices());
    Http::fake(['ml.test/v1/voices' => function () use (&$voices) {
        return $voices;
    }]);
    $catalog = app(VoiceSynthesizer::class)->catalog();
    expect($catalog->engine)->toBe('local')->and($catalog->state)->toBe('ready')->and($catalog->default)->toBe('aldo')
        ->and($catalog->find('elena')?->state)->toBe('loading')
        ->and($catalog->toArray()['voices'][0])->toMatchArray(['key' => 'aldo', 'installed' => true, 'accent' => 'MX'])
        ->and($catalog->resolve('nadie'))->toBe('aldo')->and($catalog->resolve('elena'))->toBe('elena');

    config(['igr-ai.voice.default' => 'elena']);
    expect(app(VoiceSynthesizer::class)->catalog()->state)->toBe('loading');

    $voices = Http::response(voiceVoices(['available' => false]));
    expect(app(VoiceSynthesizer::class)->catalog()->state)->toBe('missing');
    $voices = Http::response('', 500);
    expect(app(VoiceSynthesizer::class)->catalog()->state)->toBe('down');
    config(['igr-predictions.ml.url' => '']);
    expect(app(VoiceSynthesizer::class)->catalog()->state)->toBe('off');
    config(['igr-ai.voice.engine' => 'off']);
    expect(app(VoiceSynthesizer::class)->catalog()->toArray())->toMatchArray(['engine' => 'off', 'state' => 'off', 'voices' => []]);
});

it('con un servicio externo manda /audio/speech con su clave, el formato y la voz de su lista', function () {
    config(['igr-ai.voice.engine' => 'api', 'igr-ai.voice.api_url' => 'https://voz.example.com/v1/', 'igr-ai.voice.api_key' => 'sk-voz',
        'igr-ai.voice.api_model' => 'tts-1-hd', 'igr-ai.voice.api_voices' => 'nova, alloy', 'igr-ai.voice.default' => 'aldo']);
    $catalog = app(VoiceSynthesizer::class)->catalog();
    expect($catalog->state)->toBe('ready')->and($catalog->default)->toBe('nova')->and(array_map(fn ($v) => $v->key, $catalog->voices))->toBe(['nova', 'alloy']);

    $speech = Http::response(adtsFrames(47), 200, ['Content-Type' => 'audio/aac']);
    Http::fake(['voz.example.com/*' => function () use (&$speech) {
        return $speech;
    }]);
    $audio = app(VoiceSynthesizer::class)->synthesize('Hola, te llega mañana.', 'elena', 1.1, 'm4a');
    expect($audio->engine)->toBe('api')->and($audio->voice)->toBe('nova')->and($audio->mime)->toBe('audio/aac')
        // 47 cuadros de 1024 muestras a 24 kHz.
        ->and($audio->seconds)->toBe(2.0)->and($audio->extension())->toBe('aac');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://voz.example.com/v1/audio/speech' && $r->header('Authorization') === ['Bearer sk-voz']
        && $r['model'] === 'tts-1-hd' && $r['input'] === 'Hola, te llega mañana.' && $r['voice'] === 'nova' && $r['response_format'] === 'aac' && $r['speed'] === 1.1);

    $speech = Http::response(['error' => 'límite'], 429);
    expect(fn () => app(ApiSynthesizer::class)->synthesize('Hola', 'alloy', 1.0, 'ogg_opus'))->toThrow(SynthesisFailed::class, 'HTTP 429');

    config(['igr-ai.voice.api_voices' => '']);
    expect(app(VoiceSynthesizer::class)->catalog()->state)->toBe('incomplete');
    config(['igr-ai.voice.api_key' => null, 'igr-ai.voice.api_voices' => 'nova']);
    expect(app(VoiceSynthesizer::class)->catalog()->state)->toBe('incomplete')
        ->and(fn () => app(VoiceSynthesizer::class)->synthesize('Hola', '', 1.0, 'm4a'))->toThrow(SynthesisFailed::class);
});

it('mide la duración de un OGG/Opus y de un AAC sin decodificarlos, y si no puede la estima', function () {
    // OpusHead con pre-skip de 312 y la última página en la muestra 48.312: un segundo.
    $ogg = 'OggS'.str_repeat("\0", 24).'OpusHead'."\x01\x01".pack('v', 312).str_repeat("\0", 8)
        .'OggS'."\0\x04".pack('P', 48312).str_repeat("\0", 20);
    expect(AudioDuration::ogg($ogg))->toBe(1.0)
        ->and(AudioDuration::of($ogg, 'audio/ogg'))->toBe(1.0)
        ->and(AudioDuration::adts(adtsFrames(94)))->toEqualWithDelta(4.01, 0.01)
        ->and(AudioDuration::adts('no es audio'))->toBeNull()
        ->and(AudioDuration::of('ftyp', 'audio/mp4', str_repeat('a', 45)))->toBe(3.0)
        ->and(AudioDuration::estimate(''))->toBe(1.0);
});

it('el cupo diario es por espacio de trabajo', function () {
    config(['igr-ai.voice.daily_limit' => 2]);
    expect(VoiceSynthesis::reserve('ws_a'))->toBeTrue()->and(VoiceSynthesis::reserve('ws_a'))->toBeTrue()
        ->and(VoiceSynthesis::reserve('ws_a'))->toBeFalse()->and(VoiceSynthesis::reserve('ws_b'))->toBeTrue()
        ->and(VoiceSynthesis::usedToday('ws_a'))->toBe(3)->and(VoiceSynthesis::usedToday('ws_b'))->toBe(1);
    config(['igr-ai.voice.daily_limit' => 0]);
    expect(VoiceSynthesis::reserve('ws_a'))->toBeTrue();
    expect(VoiceSynthesis::speed(3.0))->toBe(1.25)->and(VoiceSynthesis::speed(0.1))->toBe(0.8)
        ->and(VoiceSynthesis::engine())->toBe('local');
    config(['igr-ai.voice.engine' => 'otro']);
    expect(VoiceSynthesis::engine())->toBe('off')->and(app(VoiceSynthesizer::class))->toBeInstanceOf(ConfiguredSynthesizer::class);
});

it('la plataforma muestra la voz, la prueba con audio y empieza la descarga de una voz', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    Http::fake([
        'ml.test/v1/voices/elena/install' => Http::response(['voice' => 'elena', 'state' => 'loading']),
        'ml.test/v1/voices' => Http::response(voiceVoices()),
    ]);
    $ai = collect($this->actingAs($admin)->getJson('/api/platform/settings')->assertOk()->json('sections'))->firstWhere('key', 'ai');
    $keys = collect($ai['fields'])->pluck('key')->all();
    expect($keys)->toContain('voice_engine', 'voice_default', 'voice_api_url', 'voice_api_key', 'voice_api_model', 'voice_api_voices', 'voice_max_chars', 'voice_daily_limit')
        ->and($ai['info']['voice'])->toMatchArray(['engine' => 'local', 'state' => 'ready', 'default' => 'aldo'])
        ->and($ai['info']['voice']['voices'])->toHaveCount(2);

    $this->actingAs($admin)->postJson('/api/platform/settings/ai/voices/elena/install')->assertStatus(202)->assertJson(['state' => 'loading']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'platform.voice_installed']);

    $fake = FakeVoiceSynthesizer::install();
    $res = $this->actingAs($admin)->postJson('/api/platform/settings/ai/voice/test', ['voice' => 'elena'])->assertOk();
    expect($res->headers->get('Content-Type'))->toBe('audio/mp4')->and($res->headers->get('X-Igr-Voice'))->toBe('elena')
        ->and($fake->calls[0])->toMatchArray(['voice' => 'elena', 'format' => 'm4a']);
    $fake->failsWith('timeout');
    $this->actingAs($admin)->postJson('/api/platform/settings/ai/voice/test')->assertUnprocessable()->assertJson(['ok' => false, 'reason' => 'timeout']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'platform.voice_tested']);

    // Guardar el motor externo con una URL pública y voces; una lista mal escrita no se guarda.
    $this->actingAs($admin)->putJson('/api/platform/settings/ai', ['values' => [
        'voice_engine' => 'api', 'voice_api_url' => 'https://voz.example.com/v1', 'voice_api_key' => 'sk-voz', 'voice_api_voices' => 'nova, alloy',
        'voice_max_chars' => 800,
    ]])->assertOk();
    expect(config('igr-ai.voice.engine'))->toBe('api')->and(config('igr-ai.voice.max_chars'))->toBe(800)->and(ApiSynthesizer::voiceNames())->toBe(['nova', 'alloy']);
    $this->actingAs($admin)->putJson('/api/platform/settings/ai', ['values' => ['voice_api_voices' => 'nova;; drop']])->assertUnprocessable();
    $this->actingAs($admin)->putJson('/api/platform/settings/ai', ['values' => ['voice_max_chars' => 5000]])->assertUnprocessable();

    // Nadie más que la plataforma.
    $owner = $this->userWith2fa();
    $this->actingAs($owner)->postJson('/api/platform/settings/ai/voice/test')->assertForbidden();
});

it('la revisión de la instalación dice cómo está la voz del agente', function () {
    $check = fn () => collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'media.voice');
    config(['igr-ai.voice.engine' => 'off']);
    expect($check()->status)->toBe('info')->and($check()->link)->toBe('pestana=ajustes&seccion=ai');

    config(['igr-ai.voice.engine' => 'local']);
    $voices = Http::response(voiceVoices());
    Http::fake(['ml.test/*' => function () use (&$voices) {
        return $voices;
    }]);
    expect($check()->status)->toBe('ok')->and($check()->title)->toContain('Aldo');
    $failed = voiceVoices();
    $failed['voices'][0]['state'] = 'failed';
    $failed['voices'][0]['error'] = 'OSError: sin disco';
    $voices = Http::response($failed);
    expect($check()->status)->toBe('warning')->and($check()->items[0])->toContain('sin disco');
    $voices = Http::response(voiceVoices(['available' => false]));
    expect($check()->status)->toBe('warning')->and($check()->title)->toContain('programa de voz');
    $voices = Http::response('', 502);
    expect($check()->status)->toBe('warning');

    config(['igr-ai.voice.engine' => 'api', 'igr-ai.voice.api_url' => 'https://voz.example.com/v1', 'igr-ai.voice.api_key' => null]);
    expect($check()->status)->toBe('warning');
    config(['igr-ai.voice.api_key' => 'k', 'igr-ai.voice.api_voices' => 'nova']);
    expect($check()->status)->toBe('ok')->and($check()->detail)->toContain('aviso de privacidad');
});

/** Cuadros ADTS de AAC a 24 kHz (índice 6) con un bloque cada uno, de 16 bytes. */
function adtsFrames(int $count): string
{
    $length = 16;
    $header = chr(0xFF).chr(0xF1).chr((1 << 6) | (6 << 2)).chr(($length >> 11) & 0x03).chr(($length >> 3) & 0xFF).chr((($length & 0x07) << 5) | 0x1F).chr(0xFC);

    return str_repeat($header.str_repeat("\0", $length - 7), $count);
}
