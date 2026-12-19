<?php

use App\Support\Pii\Pii;

it('enmascara correos, teléfonos y nombres', function () {
    expect(Pii::maskEmail('ana.ruiz@ejemplo.com'))->toBe('a*******@e******.com')
        ->and(Pii::maskPhone('+573001234567'))->toBe('+57*******567')
        ->and(Pii::maskString('Ana'))->toBe('A**');
});

it('enmascara claves personales en cualquier nivel de un arreglo', function () {
    $out = Pii::mask(['order' => ['billing' => ['email' => 'ana@ejemplo.com', 'city' => 'Manizales']], 'phone' => '3001234567']);
    expect($out['order']['billing']['email'])->not->toContain('ana@')
        ->and($out['order']['billing']['city'])->toBe('Manizales')
        ->and($out['phone'])->not->toBe('3001234567');
});

it('limpia correos y teléfonos de un texto libre sin borrar lo demás', function () {
    expect(Pii::scrub('Falló /order/billing con ana@ejemplo.com y 300 123 4567'))
        ->toBe('Falló /order/billing con a**@e******.com y 30*****567');
});

it('reconoce las claves personales escritas de otra forma sin enmascarar lo que no lo es', function () {
    $personal = [
        'customer_email' => 'ana@ejemplo.com', 'billingPhone' => '+573001234567', 'Email' => 'ana@ejemplo.com',
        'first-name' => 'Ana', 'clientIP' => '181.50.10.7', 'access_token' => 'EAAG123456', 'webhook_secret' => 'whsec_abc',
        'X-Igr-Signature' => 't=1,v1=abc', 'customer_name' => 'Ana Ruiz', 'Authorization' => 'Bearer xyz',
    ];
    $other = [
        'product_name' => 'Pintura azul', 'template_name' => 'carrito_1', 'has_email' => true, 'phone_count' => 3,
        'input_tokens' => 1200, 'max_tokens' => 400, 'city' => 'Manizales', 'public_key' => 'pk_abc', 'event' => 'order.paid',
    ];
    $out = Pii::mask($personal + $other + ['nested' => ['shipping_address' => ['city' => 'Pereira', 'line' => 'Cra 1']]]);

    foreach ($personal as $key => $value) {
        expect($out[$key])->toBeString()->not->toBe($value);
    }
    foreach ($other as $key => $value) {
        expect($out[$key])->toBe($value);
    }
    expect($out['nested']['shipping_address'])->toBeString()->not->toContain('Cra 1')
        ->and(Pii::key('billingPhone'))->toBe('billing_phone')
        ->and(Pii::key('clientIP'))->toBe('client_ip')
        ->and(Pii::key('X-Igr-Signature'))->toBe('x_igr_signature');
});

it('el mensaje de una excepción para un log va sin correos ni teléfonos y cortado', function () {
    $e = new RuntimeException("SQLSTATE[23000]: insert into contacts values ('ana@ejemplo.com', '+57 300 123 4567')".str_repeat(' x', 400));

    $logged = Pii::error($e);
    expect($logged)->not->toContain('ana@ejemplo.com')->not->toContain('300 123 4567')
        ->and(mb_strlen($logged))->toBe(300)
        ->and(Pii::error($e, 40))->toBe('SQLSTATE[23000]: insert into contacts va');
});

it('quita los tokens de un texto: de una URL, después de Bearer y los de Meta sueltos (0.69.9)', function () {
    $url = 'cURL error 28: Operation timed out for https://graph.facebook.com/v27.0/act_1/insights?after=QVFI&access_token=EAABsecreto123&appsecret_proof=abc&limit=500';

    expect(Pii::scrub($url))->toBe('cURL error 28: Operation timed out for https://graph.facebook.com/v27.0/act_1/insights?after=QVFI&access_token=[oculto]&appsecret_proof=[oculto]&limit=500')
        ->and(Pii::redactSecrets('Authorization: Bearer EAABwzLixnjYBAKlargo123'))->toBe('Authorization: Bearer [oculto]')
        ->and(Pii::redactSecrets('Authorization: OAuth abcdefghij123'))->toBe('Authorization: OAuth [oculto]')
        ->and(Pii::redactSecrets('token suelto EAABwzLixnjYBAOabcdefghijklmnopqrst fin'))->toBe('token suelto [oculto] fin')
        ->and(Pii::redactSecrets('refresh_token=1//abc&client_secret=GOCSPX-xyz&fb_exchange_token=zz'))->toBe('refresh_token=[oculto]&client_secret=[oculto]&fb_exchange_token=[oculto]')
        ->and(Pii::redactSecrets('Sin secretos: la campaña 12 de noviembre'))->toBe('Sin secretos: la campaña 12 de noviembre');
});
