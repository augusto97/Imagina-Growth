<?php

declare(strict_types=1);

use App\Domain\Inbox\Understanding\Voice\SpeechText;

/* Qué se dice y qué se escribe cuando el agente responde con voz (0.24.0, docs/diseno/voz.md §3.2). */

it('dice los precios en palabras en la moneda del negocio', function (string $reply, string $currency, string $spoken) {
    $plan = SpeechText::plan($reply, $currency);
    expect($plan->textOnly)->toBeFalse()
        ->and($plan->spoken)->toBe($spoken);
})->with([
    'COP con miles' => ['La asesoría cuesta $85.000 al mes.', 'COP', 'La asesoría cuesta ochenta y cinco mil pesos al mes.'],
    'COP en mil' => ['Te sale en $85 mil pesos.', 'COP', 'Te sale en ochenta y cinco mil pesos.'],
    'MXN con comas' => ['El envío cuesta $1,250 y llega mañana.', 'MXN', 'El envío cuesta mil doscientos cincuenta pesos y llega mañana.'],
    'USD con decimales' => ['Son US$ 12,50 en total.', 'COP', 'Son doce dólares con cincuenta centavos en total.'],
    'USD por su nombre' => ['Cuesta 20 dólares.', 'USD', 'Cuesta veinte dólares.'],
    'millones exactos' => ['El plan anual vale $1.000.000.', 'COP', 'El plan anual vale un millón de pesos.'],
    'millones con decimales' => ['Facturamos $1,2 millones el mes pasado.', 'COP', 'Facturamos un millón doscientos mil pesos el mes pasado.'],
    'uno en masculino' => ['Te cobramos $21.000 y $1.', 'COP', 'Te cobramos veintiún mil pesos y un peso.'],
    'moneda del espacio' => ['Total: $300', 'USD', 'Total: trescientos dólares.'],
]);

it('dice horas, porcentajes y miles', function (string $reply, string $spoken) {
    expect(SpeechText::plan($reply, 'COP')->spoken)->toBe($spoken);
})->with([
    'tarde' => ['Te esperamos a las 3:30 p. m.', 'Te esperamos a las tres y treinta de la tarde.'],
    'mañana' => ['Abrimos a las 9:00 am', 'Abrimos a las nueve de la mañana.'],
    'veinticuatro horas' => ['Atendemos de 9:00 a 18:00.', 'Atendemos de nueve a seis de la tarde.'],
    'mediodía' => ['Cerramos a las 12:00 p.m.', 'Cerramos a las doce del mediodía.'],
    'una' => ['Llega a la 1:15 pm', 'Llega a la una y quince de la tarde.'],
    'porcentaje' => ['Tienes 15% de descuento.', 'Tienes quince por ciento de descuento.'],
    'porcentaje con decimales' => ['Sube el 12,5 %.', 'Sube el doce coma cinco por ciento.'],
    'miles sueltos' => ['Ya van 10.000 pedidos.', 'Ya van diez mil pedidos.'],
]);

it('quita el formato de WhatsApp, los emojis y las viñetas', function () {
    $plan = SpeechText::plan("¡Hola! 😊 Tenemos *dos planes*:\n- _Básico_\n- Pro ✨\n\nTe ayudo a elegir 👍", 'COP');
    expect($plan->spoken)->toBe('¡Hola! Tenemos dos planes: Básico. Pro. Te ayudo a elegir.')
        ->and($plan->writtenToo)->toBeTrue()
        ->and($plan->reasons)->toContain('list');
});

it('los enlaces, teléfonos, guías y cupones van por escrito', function (string $reply, string $spoken, string $reason) {
    $plan = SpeechText::plan($reply, 'COP');
    expect($plan->spoken)->toBe($spoken)
        ->and($plan->writtenToo)->toBeTrue()
        ->and($plan->textOnly)->toBeFalse()
        ->and($plan->reasons)->toContain($reason);
})->with([
    'enlace tras dos puntos' => ['Claro que sí, puedes pagar con tarjeta o PSE aquí: https://tienda.co/pagar/123', 'Claro que sí, puedes pagar con tarjeta o PSE aquí: te dejo el enlace por escrito.', 'links'],
    'enlace en la frase' => ['Entra a https://tienda.co/catalogo para ver todos los modelos que tenemos.', 'Entra al enlace que te dejo por escrito para ver todos los modelos que tenemos.', 'links'],
    'cupón con su nombre' => ['Usa el cupón BIENVENIDA10 al pagar y te llega gratis.', 'Usa el cupón que te dejo por escrito al pagar y te llega gratis.', 'codes'],
    'cupón tras es' => ['Tu código de descuento es VERANO y vence el domingo.', 'Tu código de descuento te lo dejo por escrito y vence el domingo.', 'codes'],
    'teléfono' => ['Si prefieres, escríbenos al +57 300 123 4567 y te atendemos de una.', 'Si prefieres, escríbenos al número que te dejo por escrito y te atendemos de una.', 'codes'],
    'guía' => ['Tu pedido ya salió y el número de guía es 7012345678901, llega en dos días.', 'Tu pedido ya salió y el número de guía te lo dejo por escrito, llega en dos días.', 'codes'],
    'correo' => ['Mándanos la foto del comprobante a pagos@tienda.co y lo revisamos hoy mismo.', 'Mándanos la foto del comprobante al correo que te dejo por escrito y lo revisamos hoy mismo.', 'codes'],
]);

it('decide cuándo va también por escrito', function () {
    expect(SpeechText::plan('Claro, te llega mañana antes del mediodía.', 'COP')->voiceOnly())->toBeTrue()
        ->and(SpeechText::plan('Claro, te llega mañana.', 'COP', 'always')->writtenToo)->toBeTrue()
        // Más de dos cifras de dinero o una con decimales: también escrito.
        ->and(SpeechText::plan('Tenemos de $20.000, $35.000 y $50.000.', 'COP')->reasons)->toContain('money')
        ->and(SpeechText::plan('Tenemos de $20.000 y $35.000.', 'COP')->writtenToo)->toBeFalse()
        ->and(SpeechText::plan('Son 12,50 dólares.', 'COP')->reasons)->toContain('decimals')
        // «Nunca»: sin texto escrito, lo que solo se puede leer deja la respuesta sin voz.
        ->and(SpeechText::plan('Claro, te llega mañana.', 'COP', 'never')->voiceOnly())->toBeTrue()
        ->and(SpeechText::plan('Paga aquí: https://tienda.co/p/1 cuando quieras.', 'COP', 'never')->reasons)->toBe(['written_needed']);
});

it('no hay voz si es larga, lleva botones, es casi toda enlaces o queda vacía', function () {
    expect(SpeechText::plan(str_repeat('Hola, ¿cómo estás? ', 40), 'COP', 'auto', 600)->reasons)->toBe(['long'])
        ->and(SpeechText::plan('¿Qué prefieres?', 'COP', 'auto', 600, true)->reasons)->toBe(['buttons'])
        ->and(SpeechText::plan('https://tienda.co/catalogo/zapatos-de-cuero-para-hombre', 'COP')->textOnly)->toBeTrue()
        ->and(SpeechText::plan('👍🙌', 'COP')->reasons)->toBe(['empty'])
        ->and(SpeechText::plan('   ', 'COP')->reasons)->toBe(['empty'])
        ->and(SpeechText::plan("Tenemos:\n1. A\n2. B\n3. C\n4. D\n5. E\n6. F\n7. G", 'COP')->reasons)->toBe(['long_list']);
});

it('no toca los números chicos ni las palabras en mayúscula', function () {
    $plan = SpeechText::plan('El IVA está incluido y llega en 3 a 5 días hábiles, desde 2026.', 'COP');
    expect($plan->spoken)->toBe('El IVA está incluido y llega en 3 a 5 días hábiles, desde 2026.')
        ->and($plan->voiceOnly())->toBeTrue();
});
