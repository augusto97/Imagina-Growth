<?php

declare(strict_types=1);

use App\Support\Console\KeepGoing;
use Illuminate\Support\Facades\Log;

it('sigue con los demás cuando uno falla y anota cuál, sin el mensaje del error', function () {
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = [$message->message, $message->context];
    });
    $done = [];
    $ok = KeepGoing::each('prueba', ['a', 'b', 'c'], function (string $item) use (&$done): void {
        if ($item === 'b') {
            throw new RuntimeException('ana@correo.test no existe');
        }
        $done[] = $item;
    }, fn (string $item): array => ['id' => $item]);

    expect($ok)->toBe(2)->and($done)->toBe(['a', 'c'])->and($logged)->toHaveCount(1);
    [$message, $context] = $logged[0];
    expect($message)->toBe(KeepGoing::LOG)
        ->and($context)->toMatchArray(['task' => 'prueba', 'id' => 'b', 'error' => RuntimeException::class])
        ->and(json_encode($context))->not->toContain('ana@correo.test');
});

it('dice si una parte salió bien', function () {
    expect(KeepGoing::run('prueba', fn () => null))->toBeTrue()
        ->and(KeepGoing::run('prueba', fn () => throw new LogicException('x')))->toBeFalse();
});
