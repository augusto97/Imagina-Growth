<?php

/* Solo lo que cambia frente a lang/es/procedures.php (RegionalFileLoader). */
return [
    'store' => [
        'contraentrega' => [
            'name' => 'Pago contra entrega',
            'trigger' => 'El cliente pregunta si puede pagar cuando le llegue el pedido (pago contra entrega).',
            'steps' => "1. Confirma que se puede pagar contra entrega en [ciudades o zonas] y que tiene un cargo de [cargo].\n"
                ."2. Pide los datos del pedido: producto, cantidad, nombre de quien recibe, calle y número, colonia, ciudad, código postal y celular.\n"
                ."3. Lee el pedido completo y pide que lo confirme.\n"
                .'4. Explica que debe tener el dinero listo al recibir y que el pedido llega en [tiempo de entrega].',
            'cautions' => 'No ofrezcas pago contra entrega fuera de [ciudades o zonas] ni inventes el valor del cargo.',
        ],
        'transferencia' => [
            'name' => 'Pago por transferencia SPEI y comprobante',
            'trigger' => 'El cliente quiere pagar por transferencia (SPEI), en OXXO, o manda el comprobante del pago.',
            'steps' => "1. Comparte los datos para pagar: [banco, CLABE y a nombre de quién] o [referencia para pagar en OXXO].\n"
                ."2. Pide que mande la foto o la captura del comprobante por este chat.\n"
                .'3. Cuando lo mande, agradece y dile que el equipo lo confirma en [tiempo de confirmación] y envía el pedido.',
        ],
    ],
];
