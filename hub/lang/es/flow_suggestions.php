<?php

/*
 * La mejora de la semana de las automatizaciones (0.89.0, docs/diseno/se-mantiene-solo.md §4; `Domain\Flows\Suggestions\SuggestionText`). Cada
 * una dice qué pasa con su cifra y qué cambia, sin prometer cuánto va a vender.
 */
return [
    'rules' => [
        'missing_channel' => [
            'title' => 'Escribe también por WhatsApp',
            'why' => 'En los últimos 30 días entraron :entered personas y :people aceptaron que les escribas por WhatsApp. Hoy les llegan correos.',
            'change_first' => 'Con el cambio, el primer mensaje sale por WhatsApp. A quien no lo acepta le llega el correo de siempre: nadie recibe más mensajes que hoy.',
            'change_later' => 'Con el cambio, uno de los mensajes sale por WhatsApp. A quien no lo acepta le llega el correo de siempre: nadie recibe más mensajes que hoy.',
        ],
        'late' => [
            'title' => 'Escribe antes',
            'why_cart' => 'Hoy el primer mensaje sale :time después de que el carrito queda abandonado.',
            'why_checkout' => 'Hoy el primer mensaje sale :time después de que la persona empieza a pagar y no termina.',
            'change' => 'Con el cambio sale una hora después, cuando todavía tiene la compra en mente. Los textos y los demás mensajes quedan igual.',
        ],
        'single_try' => [
            'title' => 'Insiste una vez más',
            'why_cart' => 'En los últimos 30 días, :people personas recibieron el único mensaje y :missed no compraron.',
            'why_payment' => 'En los últimos 30 días, :people personas recibieron el único mensaje y :missed no pagaron.',
            'why_quote' => 'En los últimos 30 días, :people personas recibieron el único mensaje y :missed no se decidieron.',
            'why_plain' => 'En los últimos 30 días, :people personas recibieron un mensaje y nada más.',
            'change_cart_email' => 'Con el cambio, un día después sale otro correo, para quien todavía no compra. No regala ningún descuento.',
            'change_cart_whatsapp' => 'Con el cambio, un día después sale otro WhatsApp, para quien no compró ni te escribió. No regala ningún descuento.',
            'change_payment_email' => 'Con el cambio, un día después sale otro correo, para quien todavía no paga: le recuerda que el pedido se puede cancelar.',
            'change_payment_whatsapp' => 'Con el cambio, un día después sale otro WhatsApp, para quien no pagó ni te escribió: le recuerda que el pedido se puede cancelar.',
            'change_quote_email' => 'Con el cambio, un día después sale otro correo, para quien no te escribió y sigue con la cotización abierta.',
            'change_quote_whatsapp' => 'Con el cambio, un día después sale otro WhatsApp, para quien no te escribió y sigue con la cotización abierta.',
        ],
        'unseen_replies' => [
            'title' => 'Entérate cuando respondan',
            'why' => 'En los últimos 30 días, :people personas respondieron estos WhatsApp y pasó un día sin que nadie les contestara.',
            'change_email' => 'Con el cambio, te avisamos por correo cuando alguien responde.',
            'change_team' => 'Con el cambio, cuando alguien responde, el chat le queda a una persona de tu equipo.',
            'change_stops' => 'Esa persona deja de recibir los mensajes que siguen: ya está hablando contigo.',
        ],
        'coupon_first' => [
            'title' => 'Deja el descuento para el final',
            'why' => 'El primer mensaje ya regala :discount. En los últimos 30 días les llegó a :people personas, y algunas pueden comprar sin él.',
            'change' => 'Con el cambio, el primero recuerda la compra sin descuento. El descuento sale en el último, para quien todavía no compra.',
        ],
        'no_opens' => [
            'title' => 'Prueba otro asunto',
            'why' => 'De :sent correos con este asunto, abrieron :opened.',
            'change' => 'Con el cambio, la mitad recibe el asunto nuevo y la otra mitad el de siempre. En dos semanas te contamos cuál abren más.',
        ],
        'idle_last' => [
            'title' => 'Quita el último mensaje',
            'why_order' => 'El último mensaje salió :sent veces y después nadie compró, hizo clic ni respondió.',
            'why_other' => 'El último mensaje salió :sent veces y después nadie hizo clic, respondió ni llegó a tu meta.',
            'change' => 'Con el cambio termina un mensaje antes. Los demás quedan igual.',
        ],
    ],

    'meta' => 'Meta tiene que aprobar este WhatsApp antes de que salga: lo mandamos a revisión cuando apliques o ajustes el cambio. Al aplicarlo, se publica solo cuando lo apruebe.',

    // Lo que ya se decidió: en la lista, dentro de la automatización y para quien llega con un enlace de antes.
    'settled' => [
        'waiting' => 'Meta está revisando el mensaje de WhatsApp. El cambio se publica solo cuando lo apruebe.',
        'paused' => 'La automatización está apagada: el cambio se publica cuando la enciendas y Meta apruebe el mensaje.',
        'drafted' => 'El cambio está en el borrador. Publícalo cuando lo tengas listo.',
        'applied' => 'Esta mejora ya está aplicada.',
        'dismissed' => 'Esta mejora se descartó.',
        'expired' => 'Esta mejora ya no aplica: la automatización cambió o pasó mucho tiempo.',
        'reverted' => 'Esta mejora se aplicó y después se volvió a como estaba.',
    ],

    // Cómo le fue: «Desde el cambio compran 12 de cada 100 personas; antes, 8».
    'result' => [
        'goal' => 'Desde el cambio :verb :after de cada 100 personas; antes, :before.',
        'verbs' => [
            'buy' => 'compran',
            'pay' => 'pagan',
            'client' => 'se vuelven clientes',
            'book' => 'agendan',
            'goal' => 'llegan a tu meta',
            'engaged' => 'hacen clic o responden',
        ],
        'opens' => 'El asunto nuevo lo abren :after de cada 100 personas; el de siempre, :before.',
        'replies' => '{0} Desde el cambio respondieron :people personas y ninguna recibió respuesta en menos de un día.|{1} Desde el cambio respondieron :people personas y una recibió respuesta en menos de un día.|[2,*] Desde el cambio respondieron :people personas y :count recibieron respuesta en menos de un día.',
        'replies_before' => '{0} Antes, ninguna de :people.|{1} Antes, una de :people.|[2,*] Antes, :count de :people.',
        'coupons' => 'Descuentos entregados: :after; antes, :before.',
        'span' => 'Comparamos los :days días de antes con los :days de después.',
        'span_opens' => 'Los dos salieron en los mismos :days días.',
        'better' => 'Funcionó: déjala así.',
        'better_opens' => 'El asunto nuevo funciona mejor.',
        'same' => 'La diferencia es pequeña y puede ser casualidad.',
        'equal' => 'Todo sigue igual que antes.',
        'equal_opens' => 'Los abren igual.',
        'worse' => 'Te conviene volver a como estaba.',
        'worse_opens' => 'Te conviene dejar el de siempre.',
        'few' => 'Pasaron pocas personas para saber si sirvió: :after desde el cambio y :before antes. Déjala así o vuelve a como estaba.',
        'few_opens' => 'Salieron pocos correos para saber cuál abren más: :after con el asunto nuevo y :before con el de siempre.',
        'few_replies' => '{0} Desde el cambio no ha respondido nadie.|{1} Desde el cambio respondió una persona: todavía es poco para contarte más.|[2,*] Desde el cambio respondieron :count personas: todavía es poco para contarte más.',
    ],
];
