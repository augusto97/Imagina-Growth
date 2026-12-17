<?php

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Capture\Http\Public\PublicCapture;
use App\Domain\Loyalty\Http\Public\PublicSite as LoyaltyPublicSite;
use App\Support\Net\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/*
 * 0.67.0, auditoría B5 y B21: los topes de las rutas públicas cuentan por red (`ClientIp`: IPv4 tal cual, IPv6 por su /64,
 * en HMAC), no por la IP completa en claro. Con IPv6 una sola máquina tiene 2^64 direcciones: cambiar los últimos bloques
 * ya no da más intentos.
 */

dataset('topes por red', [
    'reservas' => [fn (Request $r) => app(PublicBooking::class)->limited($r, 'prueba', 2)],
    'página de captura' => [fn (Request $r) => app(PublicCapture::class)->limited($r, 'prueba', 2)],
    'fidelización' => [fn (Request $r) => app(LoyaltyPublicSite::class)->limited($r, 'prueba', 2)],
]);

it('cambiar la IPv6 dentro del mismo /64 no da más intentos', function (Closure $limited) {
    $ip = fn (string $tail) => Request::create('/p/x', 'POST', server: ['REMOTE_ADDR' => '2800:e2:1:2::'.$tail]);

    expect($limited($ip('1')))->toBeFalse()
        ->and($limited($ip('2')))->toBeFalse()
        ->and($limited($ip('3')))->toBeTrue()
        // otra red sigue con su cupo
        ->and($limited(Request::create('/p/x', 'POST', server: ['REMOTE_ADDR' => '2800:e2:1:3::1'])))->toBeFalse();
})->with('topes por red');

it('el limitador del handshake cuenta por red, no por la IP en claro', function () {
    $request = Request::create('/api/connect/exchange', 'POST', server: ['REMOTE_ADDR' => '181.50.6.6']);
    $limit = RateLimiter::limiter('connect')($request);

    expect((string) $limit->key)->toBe('connect:'.ClientIp::key('181.50.6.6'))->not->toContain('181.50');
});
