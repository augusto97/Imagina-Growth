<?php

use App\Domain\BankNotices\Reading\NoticeAmount;

/** @return list<string> */
function bankAmounts(string $raw, ?array $style = null): array
{
    return array_map(fn (NoticeAmount $r): string => $r->value, NoticeAmount::readings($raw, $style));
}

it('lee un valor escrito de diez formas', function (string $raw, string $value) {
    expect(bankAmounts($raw))->toBe([$value]);
})->with([
    ['1.250.000,00', '1250000.00'], ['1,250,000.00', '1250000.00'], ['1.250.000', '1250000.00'], ['1,250,000', '1250000.00'], ["1'250.000", '1250000.00'],
    ["1'250.000,50", '1250000.50'], ['1250000', '1250000.00'], ['1.250,50', '1250.50'], ['1,250.50', '1250.50'], ['120000,00', '120000.00'], ['99.9', '99.90'], ['1’250.000', '1250000.00'],
]);

it('no adivina: si se puede leer de dos formas, salen las dos', function () {
    expect(bankAmounts('1.250'))->toBe(['1250.00', '1.25'])
        ->and(bankAmounts('120,000'))->toBe(['120000.00', '120.00']);
});

it('después manda lo que se dijo la primera vez', function () {
    $colombia = ['thousands' => '.', 'decimal' => null];
    expect(bankAmounts('1.250', $colombia))->toBe(['1250.00'])
        ->and(bankAmounts('1.250,50', $colombia))->toBe(['1250.50'])
        ->and(bankAmounts('1250', $colombia))->toBe(['1250.00'])
        // El banco cambió la forma de escribirlo: se pregunta.
        ->and(bankAmounts('1,250', $colombia))->toBe([])
        ->and(bankAmounts('1,250.50', $colombia))->toBe([])
        ->and(bankAmounts('12.50', $colombia))->toBe([])
        ->and(bankAmounts('1.250', ['thousands' => null, 'decimal' => ',']))->toBe(['1250.00'])
        ->and(bankAmounts('1.250', ['thousands' => null, 'decimal' => '.']))->toBe([])
        ->and(bankAmounts('1.250', ['thousands' => null, 'decimal' => null]))->toBe([]);
});

it('lo que no es un valor no se lee', function (string $raw) {
    expect(bankAmounts($raw))->toBe([]);
})->with(['0', '0,00', '1.25.000', '1.2500', '12.50.00', '1,250.000,00', '4821-1', "1'25", '01.250.000', '1234567890123456', '']);

it('la moneda es la del negocio, salvo que diga otra', function () {
    expect(NoticeAmount::currency(['$'], 'COP'))->toBe('COP')->and(NoticeAmount::currency(['$'], 'MXN'))->toBe('MXN')
        ->and(NoticeAmount::currency(['$', 'us'], 'COP'))->toBe('USD')->and(NoticeAmount::currency(['bs'], 'VES'))->toBe('VES')
        ->and(NoticeAmount::currency(['$'], 'VES'))->toBe('USD')->and(NoticeAmount::currency([], 'VES'))->toBe('VES')
        ->and(NoticeAmount::currency(['cop', 'usd'], 'COP'))->toBeNull();
});
