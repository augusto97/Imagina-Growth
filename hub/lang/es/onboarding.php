<?php

/*
 * Textos del asistente de configuración que arma el servidor (docs/diseno/rediseno-v2.md §4): la línea de tiempo de
 * «Listo» según lo que quedó prendido. Las pantallas tienen sus propios textos en la SPA.
 */
return [
    // A qué se dedica el negocio (docs/diseno/rediseno-v2.md §11.1, config/igr-verticals.php).
    'verticals' => [
        'store' => ['name' => 'Tienda online', 'examples' => 'Moda, belleza, hogar, ferretería'],
        'professional' => ['name' => 'Servicios profesionales', 'examples' => 'Abogados, contadores, consultores, agencias'],
        'health' => ['name' => 'Salud y bienestar', 'examples' => 'Clínicas, estética, gimnasios, veterinarias'],
        'education' => ['name' => 'Educación', 'examples' => 'Academias, cursos, colegios, idiomas'],
        'real_estate' => ['name' => 'Inmobiliaria', 'examples' => 'Venta y arriendo de propiedades'],
        'hospitality' => ['name' => 'Turismo, hoteles y restaurantes', 'examples' => 'Hoteles, tours, restaurantes'],
        'automotive' => ['name' => 'Automotriz', 'examples' => 'Talleres, concesionarios'],
        'b2b' => ['name' => 'Empresas B2B o industria', 'examples' => 'Distribuidores, manufactura, software'],
        'other' => ['name' => 'Otro', 'examples' => 'Plomería, limpieza y cualquier otro negocio que recibe contactos'],
    ],

    'timeline' => [
        'today' => 'Hoy: tu web ya nos cuenta qué pasa y las estrategias que prendiste empiezan a trabajar.',
        'today_off' => 'Hoy: tu web ya nos cuenta qué pasa. Prende una estrategia cuando quieras.',
        'today_no_site' => 'Hoy: tus estrategias quedan listas y empiezan a trabajar con cada contacto que llegue.',
        'today_no_site_off' => 'Hoy: cuando conectes tu web o compartas tu página de contacto, empezamos a conocer a tus clientes.',
        'week' => 'Esta semana: verás los primeros mensajes enviados y las primeras ventas que recuperamos.',
        'week_services' => 'Esta semana: verás los primeros contactos respondidos al instante y las primeras citas.',
        'month' => 'Este mes: el Inicio te muestra cuánto dinero generó la plataforma, estrategia por estrategia.',
    ],

    /*
     * 0.15.0 «Tu agente aprende» y «Pruébalo»: plantillas del agente por oficio (lo que cambia son el tono, las
     * habilidades y las instrucciones), lo que pregunta cuando no encontró un tema y las preguntas de práctica.
     */
    'agent_templates' => [
        'seller' => [
            'name' => 'Vendedor',
            'description' => 'Ayuda a elegir, dice precio y disponibilidad y deja el pedido listo para pagar.',
            'instructions' => 'Ayuda a elegir con preguntas cortas. Da precios y disponibilidad solo con lo que consultes en la tienda. Cuando la persona esté lista, arma el carrito o el enlace para pagar. Si pide algo que no vendemos, dilo con amabilidad y ofrece lo más parecido.',
        ],
        'receptionist' => [
            'name' => 'Recepcionista',
            'description' => 'Resuelve dudas de servicios y horarios y agenda la cita en el chat.',
            'instructions' => 'Responde dudas de servicios, horarios y precios con lo que sabes y ofrece agendar la cita. Confirma el día y la hora antes de despedirte. Si es una urgencia o una queja, pasa el chat al equipo.',
        ],
        'advisor' => [
            'name' => 'Asesor comercial',
            'description' => 'Entiende qué necesita la persona, explica cómo trabajas y pasa al equipo a quien quiere avanzar.',
            'instructions' => 'Entiende qué necesita la persona con pocas preguntas, una a la vez. Explica cómo trabajamos con lo que sabes, sin prometer plazos ni precios que no estén escritos. Cuando haya interés real, toma sus datos o pasa el chat al equipo para cerrar.',
        ],
        'support' => [
            'name' => 'Atención al cliente',
            'description' => 'Atiende dudas de pedidos, envíos, cambios y pagos con calma.',
            'instructions' => 'Responde con calma dudas de pedidos, envíos, cambios y pagos con lo que sabes. Si no lo sabes o la persona está molesta, discúlpate y pasa el chat al equipo.',
        ],
    ],
    'agent_ask' => [
        'about' => '¿Cómo le explicarías a un cliente nuevo qué es tu negocio en dos frases?',
        'offer' => '¿Qué vendes o qué servicios das, y desde qué precio?',
        'shipping' => '¿A dónde envías, cuánto cuesta el envío y cuánto tarda?',
        'hours' => '¿Cuál es tu horario de atención?',
        'contact' => '¿Dónde te encuentran (dirección, ciudad o si es solo en línea)?',
        'payment_methods' => '¿Qué medios de pago recibes?',
        'returns' => '¿Cómo funcionan los cambios y las devoluciones?',
    ],
    'agent_practice' => [
        'store' => ['¿Hacen envíos a mi ciudad y cuánto se demora?', '¿Qué medios de pago reciben?', 'Busco un regalo, ¿qué me recomiendas?'],
        'services' => ['¿Cuánto cuesta y qué incluye?', '¿Qué horarios tienen esta semana?', '¿Dónde quedan?'],
    ],
    // «Pruébalo desde tu celular» (0.20.0): el saludo que ya va escrito en el enlace y el QR de wa.me.
    'try_greeting' => 'Hola, ¿me das información?',
];
