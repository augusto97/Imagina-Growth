<?php

use App\Domain\BankNotices\Matching\PayerName;

it('compara el nombre del banco con el de la persona', function (string $payer, string $person, string $level) {
    expect(PayerName::compare($payer, $person))->toBe($level)->and(PayerName::compare($person, $payer))->toBe($level);
})->with([
    ['GOMEZ RUIZ ANA M', 'Ana Gómez', 'same'], ['GOMEZ RUIZ ANA M', 'Ana María Gómez Ruiz', 'same'], ['ANA GOMEZ R', 'Ana Gómez Ruiz', 'same'], ['MARIA DE LOS ANGELES PEÑA', 'María Ángeles Peña', 'same'],
    ['A. GÓMEZ', 'Ana Gómez', 'likely'], ['ANA GOMEZ PEREZ', 'Ana Gómez Ruiz', 'likely'], ['GOMEZ RUI ANA', 'Ana Gómez Ruiz', 'same'],
    ['ANA GOMEZ', 'Ana', 'unknown'], ['LUIS PEREZ', 'Tatis 🌸', 'unknown'], ['', 'Ana Gómez', 'unknown'], ['ANA GOMEZ', '', 'unknown'],
    ['LUIS PEREZ', 'Ana Gómez', 'other'], ['ANA PEREZ', 'Ana Gómez', 'other'], ['PEDRO RUIZ', 'Ana Ruiz Gómez', 'other'],
    ['PINTURAS DEL SUR SAS', 'Pinturas del Sur', 'same'], ['PINTURAS DEL NORTE SAS', 'Pinturas del Sur', 'other'],
]);
