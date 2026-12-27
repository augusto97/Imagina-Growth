<?php

use App\Domain\BankNotices\Reading\NoticeAmount;
use App\Domain\BankNotices\Reading\NoticeRead;
use App\Domain\BankNotices\Reading\NoticeReader;
use App\Domain\BankNotices\Reading\NoticeText;
use App\Domain\BankNotices\Reading\NoticeTime;
use Carbon\CarbonImmutable;

/** @return array{0: int, 1: int} de qué palabra a cuál está ese texto */
function wordsOf(string $subject, string $text, string $said): array
{
    $notice = NoticeText::of($subject, $text, false);
    foreach (array_keys($notice->tokens) as $from) {
        foreach (range($from, min($from + 16, count($notice->tokens) - 1)) as $to) {
            if ($notice->raw($from, $to) === $said && $notice->line($from) === $notice->line($to)) {
                $last = [$from, $to];
            }
        }
    }

    return $last ?? throw new RuntimeException("«{$said}» no está en el aviso.");
}

/**
 * @param  array<string, string>  $fields
 * @return array{0: list<array<string, mixed>>, 1: array{thousands: string|null, decimal: string|null}}
 */
function taught(string $subject, string $text, array $fields, int $reading = 0): array
{
    $places = array_map(fn (string $said): array => wordsOf($subject, $text, $said), $fields);

    return [NoticeReader::learn($subject, $text, $places), NoticeAmount::readings($fields['amount'])[$reading]->style()];
}

$colombia = fn (string $name, string $amount, string $date = '24/12/2026 15:42', string $ref = 'M0042917', string $what = 'Recibiste una transferencia en tu cuenta terminada en *4821.'): string => "Hola, PINTURAS LA 14\n\n{$what}\n\nValor  \${$amount}\nDe  {$name}\nFecha y hora  {$date}\nReferencia  {$ref}\n\nSi no reconoces este movimiento, llámanos.";

it('reconoce los siguientes aunque cambien el nombre, el valor, la fecha y el largo', function () use ($colombia) {
    [$ways, $style] = taught('Recibiste una transferencia', $colombia('ANA GOMEZ R', '120.000,00'), ['amount' => '120.000,00', 'payer' => 'ANA GOMEZ R', 'time' => '24/12/2026 15:42', 'reference' => 'M0042917']);
    $next = NoticeReader::read($ways, $style, 'COP', 'Recibiste una transferencia', $colombia('COMERCIALIZADORA DE LOS ANDES Y DEL PACIFICO S.A.S.', '12.450.300,50', '2/1/2027 9:05', '77120098123'));
    expect($next)->toEqual(new NoticeRead('12450300.50', 'COP', 'COMERCIALIZADORA DE LOS ANDES Y DEL PACIFICO S.A.S', '2/1/2027 9:05', '77120098123'));
});

it('lee uno en una sola frase, partido donde caiga, con el nombre también en el asunto', function () {
    $mail = fn (string $first, string $name, string $amount, string $more = ''): array => ["{$first} te envió \${$amount}",
        wordwrap("Hola. Recibiste una transferencia de {$name} por \${$amount} en tu cuenta de ahorros *4821 el 24 de diciembre de 2026 a las 3:42 p. m. con la referencia 991823.{$more}", 76)];
    [$subject, $text] = $mail('Ana', 'ANA GOMEZ', '85,000.00');
    [$ways, $style] = taught($subject, str_replace("\n", ' ', $text), ['amount' => '85,000.00', 'payer' => 'ANA GOMEZ']);
    foreach ([['Luis', 'LUIS FERNANDO DE LA CRUZ MARTINEZ', '1,250.00', '1250.00'], ['María', 'MARIA P', '9,999,999.99', '9999999.99'], ['Jo', 'JO', '500', '500.00']] as [$first, $name, $amount, $value]) {
        [$subject, $text] = $mail($first, $name, $amount);
        $read = NoticeReader::read($ways, $style, 'MXN', $subject, $text);
        expect($read?->amount)->toBe($value)->and($read?->currency)->toBe('MXN')->and($read?->payer)->toBe($name);
    }
});

it('lee uno de Venezuela con el nombre arriba y el valor abajo', function () {
    $mail = fn (string $name, string $amount): string => "Pago móvil recibido\n\nMonto:\nBs. {$amount}\n\nPagador:\n{$name}\n\nReferencia:\n00123456";
    [$ways, $style] = taught('Notificación de pago móvil', $mail('PEDRO PEREZ', '1.250,50'), ['amount' => '1.250,50', 'payer' => 'PEDRO PEREZ', 'reference' => '00123456']);
    expect(NoticeReader::read($ways, $style, 'VES', 'Notificación de pago móvil', $mail('ROSA ELENA BRICEÑO DE SUAREZ', '980,00')))
        ->toEqual(new NoticeRead('980.00', 'VES', 'ROSA ELENA BRICEÑO DE SUAREZ', null, '00123456'))
        ->and(NoticeReader::read($ways, $style, 'USD', 'Notificación de pago móvil', $mail('ROSA BRICEÑO', '980,00'))?->currency)->toBe('VES');
});

it('no confunde el valor con el saldo ni con la comisión', function () {
    $mail = fn (string $amount, string $fee, string $left): string => "Recibiste una consignación\nValor: \${$amount} Comisión: \${$fee}\nSaldo disponible: \${$left}";
    [$ways, $style] = taught('Consignación', $mail('300.000,00', '1.200,00', '4.900.000,00'), ['amount' => '300.000,00']);
    expect(NoticeReader::read($ways, $style, 'COP', 'Consignación', $mail('45.000,00', '0,50', '9.000,00'))?->amount)->toBe('45000.00');
});

it('uno de otra cosa no pasa por plata que entró', function (string $what) use ($colombia) {
    [$ways, $style] = taught('Movimiento en tu cuenta', $colombia('ANA GOMEZ R', '120.000,00'), ['amount' => '120.000,00', 'payer' => 'ANA GOMEZ R']);
    expect(NoticeReader::read($ways, $style, 'COP', 'Movimiento en tu cuenta', $colombia('ANA GOMEZ R', '120.000,00')))->not->toBeNull()
        ->and(NoticeReader::read($ways, $style, 'COP', 'Movimiento en tu cuenta', $colombia('ANA GOMEZ R', '120.000,00', what: $what)))->toBeNull();
})->with(['Hiciste una compra con tu tarjeta terminada en *4821.', 'Enviaste una transferencia desde tu cuenta terminada en *4821.', 'La transferencia a tu cuenta terminada en *4821 fue rechazada.',
    'Recibiste una transferencia programada en tu cuenta terminada en *4821.', 'Te devolvimos una transferencia en tu cuenta terminada en *4821.', 'Tu cuenta terminada en *4821 tuvo un movimiento.']);

it('lo que dice más abajo que no terminó también cuenta; la publicidad, no', function () use ($colombia) {
    $text = $colombia('ANA GOMEZ R', '120.000,00');
    [$ways, $style] = taught('Recibiste una transferencia', $text, ['amount' => '120.000,00', 'payer' => 'ANA GOMEZ R']);
    $footer = "\n".implode("\n", array_fill(0, 12, 'Línea de atención'));
    expect(NoticeReader::read($ways, $style, 'COP', 'Recibiste una transferencia', $text.$footer."\nPide hoy tu crédito y paga en un año")?->amount)->toBe('120000.00')
        ->and(NoticeReader::read($ways, $style, 'COP', 'Recibiste una transferencia', $text.$footer."\nEsta transferencia está pendiente"))->toBeNull();
});

it('si el banco cambia el correo, no lee nada', function () use ($colombia) {
    [$ways, $style] = taught('Recibiste una transferencia', $colombia('ANA GOMEZ R', '120.000,00'), ['amount' => '120.000,00', 'payer' => 'ANA GOMEZ R']);
    foreach (["Recibiste una transferencia en tu cuenta terminada en *4821.\n\nMonto recibido  \$120.000,00\nDe  ANA GOMEZ R", "Recibiste una transferencia en tu cuenta terminada en *4821.\n\nValor  \$120,000.00\nDe  ANA GOMEZ R",
        "Recibiste una transferencia en tu cuenta terminada en *4821.\n\nValor  \$120.000,00\nValor  \$8.000,00\nDe  ANA GOMEZ R"] as $changed) {
        expect(NoticeReader::read($ways, $style, 'COP', 'Recibiste una transferencia', $changed))->toBeNull();
    }
});

it('lo que alguien escribió en la descripción no cambia el valor', function () use ($colombia) {
    [$ways, $style] = taught('Recibiste una transferencia', $colombia('ANA GOMEZ R', '20.000,00'), ['amount' => '20.000,00', 'payer' => 'ANA GOMEZ R']);
    $read = NoticeReader::read($ways, $style, 'COP', 'Recibiste una transferencia', $colombia('ANA GOMEZ R', '20.000,00')."\nDescripción  Valor \$900.000,00");
    expect($read?->amount ?? '20000.00')->toBe('20000.00');
});

it('junta dos que solo cambian en un nombre que nadie señaló', function () {
    $mail = fn (string $name, string $amount): string => "Recibiste una transferencia de {$name} en tu cuenta.\nValor: \${$amount}";
    [$first, $style] = taught('Aviso', $mail('ANA GOMEZ', '10.000,00'), ['amount' => '10.000,00']);
    expect(NoticeReader::read($first, $style, 'COP', 'Aviso', $mail('LUIS PEÑA', '20.000,00')))->toBeNull();
    [$second] = taught('Aviso', $mail('LUIS PEÑA', '20.000,00'), ['amount' => '20.000,00']);
    $both = NoticeReader::merge($first, $second);
    expect($both)->not->toBeNull()->and(NoticeReader::read($both, $style, 'COP', 'Aviso', $mail('ROSA DE LA CRUZ', '30.000,00'))?->amount)->toBe('30000.00')
        ->and(NoticeReader::read($both, $style, 'COP', 'Aviso', $mail('ROSA rechazada', '30.000,00')))->toBeNull();
    [$other] = taught('Aviso', "La transferencia de ANA GOMEZ fue rechazada en tu cuenta.\nValor: \$10.000,00", ['amount' => '10.000,00']);
    expect(NoticeReader::merge($first, $other))->toBeNull();
});

it('ignora los que alguien dijo que no son, y solo esos', function () use ($colombia) {
    $purchase = fn (string $shop, string $amount): string => "Realizaste una compra por \${$amount} en {$shop} con tu tarjeta *1234.\nSi no fuiste tú, llámanos.";
    $way = NoticeReader::learnToIgnore('Alerta de tu tarjeta', $purchase('TIENDA UNO', '35.000'))[0];
    expect(NoticeReader::ignores($way, 'Alerta de tu tarjeta', $purchase('LA ESQUINA DEL PAN', '7.900')))->toBeTrue()
        ->and(NoticeReader::ignores($way, 'Alerta de tu tarjeta', $colombia('ANA GOMEZ R', '120.000,00')))->toBeFalse()
        ->and(NoticeReader::ignores($way, 'Recibiste plata', $purchase('LA ESQUINA', '7.900')))->toBeFalse();
});

it('sabe si vale la pena preguntar por uno que no conoce', function () use ($colombia) {
    expect(NoticeText::of('Aviso', $colombia('ANA', '10.000'))->soundsLikeIncome())->toBeTrue()
        ->and(NoticeText::of('Tu extracto', "Ya puedes ver tu extracto de diciembre de 2026.\nLínea 018000 123456")->soundsLikeIncome())->toBeFalse()
        ->and(NoticeText::of('Alerta', 'Realizaste una compra por $35.000 en TIENDA UNO.')->soundsLikeIncome())->toBeFalse()
        ->and(NoticeText::of('Pago con QR', 'Te hicieron un pago con QR por $ 45.000')->soundsLikeIncome())->toBeTrue()
        ->and(NoticeText::of('Pago con QR', 'Hiciste un pago con QR por $ 45.000')->soundsLikeIncome())->toBeFalse()
        ->and(NoticeText::of('Aviso', $colombia('ANA', '10.000'))->soundsLikeBank())->toBeTrue()
        ->and(NoticeText::of('Hola', 'Ya les transferí los $120.000 del pedido, ¿me confirman?')->soundsLikeBank())->toBeFalse();
});

it('entiende la fecha como la escriba el banco', function (string $said, string $utc) {
    $sent = CarbonImmutable::parse('2026-12-24 20:45:00', 'UTC');
    expect(NoticeTime::read($said, 'America/Bogota', $sent)->format('Y-m-d H:i'))->toBe($utc);
})->with([
    ['24/12/2026 15:42', '2026-12-24 20:42'], ['2026-12-24 3:42 p. m.', '2026-12-24 20:42'], ['24 de diciembre de 2026 a las 3:42 pm', '2026-12-24 20:42'], ['24-dic-26, 15:42:10', '2026-12-24 20:42'],
    ['12/24/2026 15:42', '2026-12-24 20:42'], ['24/12/2026', '2026-12-24 20:45'], ['23/12/2026', '2026-12-23 17:00'], ['24/12/2020 15:42', '2026-12-24 20:45'], ['ayer', '2026-12-24 20:45'],
]);
