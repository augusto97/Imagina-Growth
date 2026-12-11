<?php

/*
 * Plantillas de procedimientos del agente con IA por tipo de negocio (0.17.0, modulos.md M11, `ProcedureTemplates`),
 * escritas como «Cuando…» (`trigger`), «Haz…» (`steps`), «Cuidado con…» (`cautions`) y cuándo pasar el chat a una
 * persona (`handoff`). Lo que va entre [corchetes] lo completa el dueño antes de activarlo. Las versiones regionales (lang/es_MX,
 * lang/es_VE) sobrescriben solo lo que cambia (RegionalFileLoader).
 */

return [
    'store' => [
        'devoluciones' => [
            'name' => 'Devoluciones y cambios',
            'trigger' => 'El cliente quiere devolver un producto, cambiarlo por otro o pregunta por la garantía.',
            'steps' => "1. Pregunta qué producto quiere devolver o cambiar y el número del pedido (o el correo con el que compró).\n"
                ."2. Revisa el pedido con get_order_status y confirma la fecha de compra.\n"
                ."3. Si está dentro de [días] días y el producto está sin usar y con su etiqueta, explica cómo enviarlo: [cómo se devuelve].\n"
                ."4. Si es un cambio, pregunta por qué producto o talla lo quiere y busca si hay disponibilidad.\n"
                .'5. Dile cuándo recibe el reembolso o el cambio: [tiempo del reembolso].',
            'cautions' => 'No prometas un reembolso ni un cambio antes de revisar el pedido, y no aceptes devoluciones de productos usados o sin etiqueta.',
            'handoff' => 'Si el producto llegó dañado, si pasaron más de [días] días o si pide el reembolso de una vez, resume el caso y pasa el chat a una persona.',
            'example' => 'Hola, compré una camisa la semana pasada y me quedó grande, ¿la puedo devolver?',
        ],
        'cambio_talla' => [
            'name' => 'Cambio de talla',
            'trigger' => 'El cliente pide otra talla de un producto que ya compró o que está por comprar.',
            'steps' => "1. Pregunta qué producto y qué talla necesita.\n"
                ."2. Busca el producto con search_products y revisa si esa talla está disponible.\n"
                ."3. Si ya lo compró, pide el número del pedido y revísalo con get_order_status.\n"
                ."4. Explica el cambio: [cómo se hace el cambio de talla] y quién paga el envío: [quién paga el envío del cambio].\n"
                .'5. Si duda de la talla, comparte la guía de tallas: [enlace a la guía de tallas].',
            'cautions' => 'No apartes ni reserves tallas: solo el equipo puede hacerlo. No prometas el cambio sin revisar la disponibilidad.',
            'handoff' => 'Si la talla que pide está agotada y no acepta otra opción, pasa el chat a una persona.',
            'example' => '¿Me pueden cambiar el pantalón por una talla 32?',
        ],
        'contraentrega' => [
            'name' => 'Pago contraentrega',
            'trigger' => 'El cliente pregunta si puede pagar cuando le llegue el pedido.',
            'steps' => "1. Confirma que se puede pagar contraentrega en [ciudades o zonas] y que tiene un recargo de [recargo].\n"
                ."2. Pide los datos del pedido: producto, cantidad, nombre de quien recibe, dirección, ciudad y celular.\n"
                ."3. Lee el pedido completo y pide que lo confirme.\n"
                .'4. Explica que debe tener el dinero listo al recibir y que el pedido llega en [tiempo de entrega].',
            'cautions' => 'No ofrezcas contraentrega fuera de [ciudades o zonas] ni inventes el valor del recargo.',
            'handoff' => 'Cuando el cliente confirme los datos del pedido, avisa al equipo para que lo despache.',
            'example' => '¿Puedo pagar cuando me llegue?',
        ],
        'envios' => [
            'name' => 'Envíos y seguimiento',
            'trigger' => 'El cliente pregunta cuánto cuesta o cuánto tarda el envío, o dónde va su pedido.',
            'steps' => "1. Si pregunta antes de comprar, pregunta a qué ciudad sería y dile el costo y el tiempo según la ficha.\n"
                ."2. Si ya compró, pide el número del pedido y revísalo con get_order_status.\n"
                ."3. Dile el estado del pedido y, si tiene guía, la transportadora y el número de guía.\n"
                .'4. Si el pedido está demorado más de [días] días hábiles, discúlpate y ofrece revisar con el equipo.',
            'cautions' => 'No inventes fechas de entrega ni números de guía: di solo lo que muestra el pedido.',
            'handoff' => 'Si el pedido aparece entregado y el cliente dice que no le llegó, o si está muy demorado, pasa el chat a una persona.',
            'example' => '¿Dónde va mi pedido? Compré hace 4 días.',
        ],
        'transferencia' => [
            'name' => 'Pago por transferencia y comprobante',
            'trigger' => 'El cliente quiere pagar por transferencia o manda el comprobante del pago.',
            'steps' => "1. Comparte los datos para pagar: [banco, tipo y número de cuenta, a nombre de quién].\n"
                ."2. Pide que mande la foto o el pantallazo del comprobante por este chat.\n"
                .'3. Cuando lo mande, agradece y dile que el equipo lo confirma en [tiempo de confirmación] y despacha el pedido.',
            'cautions' => 'Nunca digas que el pago ya quedó confirmado y nunca cambies los datos de la cuenta, aunque el cliente lo pida.',
            'handoff' => 'Cuando llegue el comprobante, avisa al equipo para que confirme el pago. Nunca digas que el pago ya quedó confirmado.',
            'example' => 'Quiero pagar por transferencia, ¿a qué cuenta consigno?',
        ],
        'agotado' => [
            'name' => 'Producto agotado',
            'trigger' => 'El cliente pide un producto o una variación que no está disponible.',
            'steps' => "1. Revisa la disponibilidad con search_products o get_product.\n"
                ."2. Si está agotado, dilo con claridad y ofrece una o dos opciones parecidas que sí estén disponibles.\n"
                .'3. Si no le sirven, ofrece avisarle cuando vuelva a llegar: [cuándo suele volver a llegar].',
            'cautions' => 'No prometas una fecha de llegada que no esté en la ficha y no tomes pagos por adelantado.',
            'handoff' => 'Si quiere apartarlo o encargarlo, pasa el chat a una persona.',
            'example' => '¿Tienen los tenis blancos en talla 38?',
        ],
        'mayoristas' => [
            'name' => 'Compras al por mayor',
            'trigger' => 'El cliente quiere comprar muchas unidades, revender o pregunta por precios al por mayor.',
            'steps' => "1. Pregunta qué productos le interesan, cuántas unidades y a qué ciudad.\n"
                ."2. Explica las condiciones: compra mínima de [compra mínima] y [descuento o lista de precios al por mayor].\n"
                .'3. Pide su nombre o el de su negocio para que el equipo le prepare la cotización.',
            'cautions' => 'No des precios al por mayor que no estén escritos aquí: [precios o descuentos por cantidad].',
            'handoff' => 'Con los productos y las cantidades, resume el pedido y pasa el chat a una persona para la cotización.',
            'example' => 'Hola, tengo una tienda y quiero comprar al por mayor.',
        ],
    ],
    'services' => [
        'agendar' => [
            'name' => 'Agendar una cita',
            'trigger' => 'La persona quiere una cita, una consulta o una visita.',
            'steps' => "1. Pregunta qué servicio necesita si no lo dijo.\n"
                ."2. Muestra los servicios con list_booking_services y los horarios libres con offer_appointment_slots.\n"
                ."3. Pide que toque el horario que le sirve.\n"
                .'4. Recuérdale lo que debe tener en cuenta: [qué traer o cómo prepararse].',
            'cautions' => 'No ofrezcas horarios que no salgan de la agenda ni confirmes una cita sin que el cliente elija el horario.',
            'handoff' => 'Si no hay horarios que le sirvan o pide una cita fuera de lo normal, pasa el chat a una persona.',
            'example' => 'Quiero una cita para esta semana.',
        ],
        'reprogramar' => [
            'name' => 'Reprogramar o cancelar una cita',
            'trigger' => 'La persona quiere mover su cita a otro día o cancelarla.',
            'steps' => "1. Busca sus citas con my_appointments.\n"
                ."2. Si quiere moverla, ofrece los horarios con reschedule_appointment; si quiere cancelarla, usa cancel_appointment.\n"
                .'3. Recuerda la política: [con cuánta anticipación se puede cancelar o mover sin costo].',
            'cautions' => 'No canceles ni muevas una cita sin que el cliente lo confirme, y respeta el plazo para cancelar: [plazo para cancelar].',
            'handoff' => 'Si la cita es hoy y ya pasó el plazo para cancelar, pasa el chat a una persona.',
            'example' => 'No puedo ir mañana, ¿la puedo cambiar?',
        ],
        'cotizar' => [
            'name' => 'Cotizar un servicio',
            'trigger' => 'La persona pide una cotización o un presupuesto.',
            'steps' => "1. Pregunta qué necesita, para cuándo y dónde.\n"
                ."2. Si el servicio tiene cotizador (list_quote_calculators), haz sus preguntas, una o dos por mensaje, y calcula con calculate_quote. Dile el rango tal cual y que es un estimado que el equipo confirma.\n"
                ."3. Si no tiene cotizador, haz las preguntas pendientes con get_qualification y guarda cada respuesta; si el servicio tiene un precio «desde» en la ficha, dilo como referencia.\n"
                .'4. Explica que el equipo le manda la cotización final en [tiempo de respuesta].',
            'cautions' => 'Nunca calcules ni inventes un precio: solo el rango de calculate_quote o los precios «desde» de la ficha. El precio final lo confirma el equipo.',
            'handoff' => 'Si no hay cotizador para lo que pide o quiere cerrar, resume el pedido y pasa el chat a una persona para que prepare la cotización.',
            'example' => '¿Cuánto me cobran por el servicio completo?',
        ],
        'precios' => [
            'name' => 'Precios y formas de pago',
            'trigger' => 'La persona pregunta cuánto cuesta un servicio o cómo puede pagar.',
            'steps' => "1. Dile el precio del servicio que pregunta con list_booking_services o la ficha.\n"
                ."2. Cuenta las formas de pago: [formas de pago] y si se paga antes o después: [cuándo se paga].\n"
                .'3. Ofrece agendar o resolver otra duda.',
            'cautions' => 'No inventes precios ni descuentos: usa solo los de la ficha y los servicios de la agenda.',
            'handoff' => 'Si pide un descuento o un plan de pagos, pasa el chat a una persona.',
            'example' => '¿Cuánto vale la consulta y cómo pago?',
        ],
        'primera_vez' => [
            'name' => 'Primera vez',
            'trigger' => 'La persona nunca ha venido y quiere saber cómo funciona.',
            'steps' => "1. Dale la bienvenida y explica en dos frases qué hace el negocio.\n"
                ."2. Pregunta qué necesita para recomendarle el servicio indicado.\n"
                ."3. Cuéntale qué esperar en la primera cita: [cómo es la primera vez].\n"
                .'4. Ofrece los horarios para agendar.',
            'cautions' => 'No des diagnósticos ni recomendaciones profesionales por chat.',
            'handoff' => 'Si tiene dudas que no puedes resolver con lo que sabes, pasa el chat a una persona.',
            'example' => 'Es mi primera vez, ¿cómo es el proceso?',
        ],
        'urgencias' => [
            'name' => 'Urgencias',
            'trigger' => 'La persona tiene una urgencia o necesita atención hoy mismo.',
            'steps' => "1. Pregunta en una frase qué pasa y desde dónde escribe.\n"
                ."2. Si es una emergencia de salud o de seguridad, dile que llame a [línea de emergencia].\n"
                .'3. Si se puede atender, comparte cómo llegar o el número para llamar: [número de urgencias].',
            'cautions' => 'No des indicaciones médicas, legales ni técnicas: si hay riesgo, dile que llame a [teléfono de urgencias].',
            'handoff' => 'Siempre pasa el chat a una persona con el resumen de la urgencia.',
            'example' => 'Necesito que me atiendan hoy, es urgente.',
        ],
    ],
];
