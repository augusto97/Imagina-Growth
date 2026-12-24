<?php

use App\Support\Money\RoundDown;

it('deja dos cifras y nunca sube (0.94.0)', function (float $amount, float $said) {
    expect(RoundDown::twoFigures($amount))->toBe($said)->and(RoundDown::twoFigures($amount))->toBeLessThanOrEqual(max(0.0, $amount) + 1e-9);
})->with([[4873200.0, 4800000.0], [5040.0, 5000.0], [999.0, 990.0], [95.5, 95.0], [12.0, 12.0], [2.96, 2.9], [1.3, 1.3], [1.26, 1.2], [0.129, 0.12], [0.004, 0.0], [0.0, 0.0], [-5.0, 0.0]]);
