<?php

use App\Support\Net\ClientIp;
use Illuminate\Http\Request;

it('una IPv4 cuenta tal cual y una IPv6 por su red /64', function () {
    expect(ClientIp::network('203.0.113.7'))->toBe('203.0.113.7')
        ->and(ClientIp::network('2001:db8:aa:bb:1:2:3:4'))->toBe('2001:db8:aa:bb::/64')
        ->and(ClientIp::network('2001:0db8:00aa:00bb:ffff:ffff:ffff:ffff'))->toBe('2001:db8:aa:bb::/64')
        ->and(ClientIp::network('::ffff:198.51.100.9'))->toBe('198.51.100.9')
        ->and(ClientIp::network(''))->toBe('unknown')
        ->and(ClientIp::network('no-es-ip'))->toBe('unknown');
});

it('la clave junta las direcciones de una misma red IPv6 y nunca lleva la IP en claro', function () {
    $a = ClientIp::key('2001:db8:aa:bb::1');
    $b = ClientIp::key('2001:db8:aa:bb:dead:beef:0:9');
    $other = ClientIp::key('2001:db8:aa:cc::1');

    expect($a)->toBe($b)->not->toBe($other)
        ->and($a)->toStartWith('ip:')->not->toContain('2001')
        ->and(ClientIp::key('203.0.113.7'))->not->toContain('203.0.113');

    $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '2001:db8:aa:bb::77']);
    expect(ClientIp::key($request))->toBe($a);
});
