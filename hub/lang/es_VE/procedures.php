<?php

/* Solo lo que cambia frente a lang/es/procedures.php (RegionalFileLoader). */
return [
    'store' => [
        'contraentrega' => [
            'name' => 'Pago contra entrega',
            'trigger' => 'El cliente pregunta si puede pagar cuando le llegue el pedido (pago contra entrega).',
            'steps' => "1. Confirma que se puede pagar contra entrega en [ciudades o zonas], en efectivo en divisas o por Pago Móvil, y si tiene un recargo de [recargo].\n"
                ."2. Pide los datos del pedido: producto, cantidad, nombre de quien recibe, dirección, sector, ciudad y celular.\n"
                ."3. Lee el pedido completo y pide que lo confirme.\n"
                .'4. Explica que debe tener el pago listo al recibir y que el pedido llega en [tiempo de entrega].',
            'cautions' => 'No ofrezcas pago contra entrega fuera de [ciudades o zonas] ni inventes el valor del recargo.',
        ],
        'transferencia' => [
            'name' => 'Pago Móvil, transferencia o Zelle y comprobante',
            'trigger' => 'El cliente quiere pagar por Pago Móvil, transferencia o Zelle, o manda el comprobante del pago.',
            'steps' => "1. Comparte los datos para pagar: [Pago Móvil: banco, teléfono y RIF], [transferencia: banco y número de cuenta] o [correo de Zelle].\n"
                ."2. Pide que mande la captura del comprobante por este chat.\n"
                .'3. Cuando lo mande, agradece y dile que el equipo lo confirma en [tiempo de confirmación] y despacha el pedido.',
        ],
    ],
];
