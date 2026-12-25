<?php

/*
 * Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md, inteligencia.md §6.18): el nombre del principal,
 * los temas y las reglas de «A quién va cada chat» en palabras (`AgentRouting`, `AgentRouter`), lo que cambia al publicar
 * (`AgentConfig::changes`), las plantillas de agentes (`AgentRoleTemplates`) y el aviso del tope del plan
 * (`EnforceAgentLimit`). Las versiones regionales (lang/es_MX, lang/es_VE) sobrescriben solo lo que cambia.
 */

return [
    'main' => 'Principal',

    // Lo que leen los demás agentes del principal para saber cuándo pasarle el chat.
    'main_description' => 'Atiende todo lo que no es de los demás agentes.',

    // Los mismos nombres que el estudio (`agent.agents.rules.value.topic_*`): se leen después de «Si habla de».
    'topics' => [
        'purchase' => 'comprar o saber precios',
        'order' => 'un pedido que ya hizo',
        'complaint' => 'una queja',
        'payment' => 'pagos o cobros',
        'booking' => 'una cita o reserva',
        'custom' => 'un tema propio',
    ],

    'rule' => [
        'name' => 'Regla :n',
        'accounts' => 'llega por :list',
        'channels' => 'llega por :list',
        'ad' => 'viene de un anuncio',
        'customer_new' => 'es un cliente nuevo',
        'customer_returning' => 'es un cliente que ya compró',
        'hours_open' => 'llega en tu horario',
        'hours_closed' => 'llega fuera de tu horario',
        // Después de «llega por…» no se repite «llega».
        'hours_open_joined' => 'en tu horario',
        'hours_closed_joined' => 'fuera de tu horario',
        // Cada tema con su verbo, como en el estudio: «quiere comprar o saber precios», no «habla de quiere comprar».
        'topic' => 'habla de :topic',
        'topic_purchase' => 'quiere comprar o saber precios',
        'topic_order' => 'pregunta por un pedido que ya hizo',
        'topic_complaint' => 'trae una queja',
        'topic_payment' => 'habla de pagos o cobros',
        'topic_booking' => 'pide una cita o reserva',
        'always' => 'Siempre',
        'if' => 'Si :conditions',
        'and' => 'y',
    ],

    'why' => [
        'none' => 'Ninguna regla se cumple: lo atiende el principal.',
        'no_rules' => 'No hay reglas: lo atiende el principal.',
        'rule' => 'Se cumple la regla :n: :rule.',
        'unavailable' => 'Se cumple la regla :n, pero :name no está atendiendo (en pausa, sin publicar o borrado): lo atiende el principal.',
        'topic' => 'Tema detectado: :topic.',
        'no_topic' => 'No se reconoce un tema claro en el mensaje.',
    ],

    'change' => [
        'name' => 'Nombre: :name',
        'role' => 'Función: :text',
        'persona' => 'Se presenta como: :name',
        'own' => 'Personaliza: :list',
        'uses_main' => 'Usa todo lo del principal',
        'transfer_all' => 'Puede pasar el chat a cualquier agente',
        'transfer_to' => 'Puede pasar el chat a: :list',
        'transfer_off' => 'No pasa el chat a otros agentes',
        'transfer_when' => 'Cuándo lo pasa: :text',
        'assignees' => 'Al pasarlo al equipo, lo asigna entre :count personas',
    ],

    'fields' => [
        'persona_name' => 'el nombre con que se presenta',
        'personality' => 'cómo habla',
        'scope' => 'de qué habla',
        'instruction_sections' => 'sus instrucciones',
        'skills' => 'lo que puede hacer',
        'actions' => 'sus acciones',
        'discount_rules' => 'el descuento',
        'follow_up' => 'el seguimiento',
        'max_steps' => 'los pasos por respuesta',
    ],

    'unavailable' => [
        'no_store' => 'Necesita una tienda en línea conectada.',
        'no_orders' => 'Cobra los pedidos de tu tienda, y los tuyos no llegan aquí.',
        'no_services' => 'Es para negocios que agendan citas.',
    ],

    'limit' => [
        'reached' => 'Tu plan permite :max agentes además del principal. Para sumar otro, pausa uno o mejora tu plan.',
        'none' => 'Tu plan no incluye agentes además del principal.',
        'notice_title' => '{1} Pausamos un agente por el cambio de plan|[2,*] Pausamos :count agentes por el cambio de plan',
        'notice_body' => 'Tu plan ahora permite :max agentes además del principal. Pausamos los más nuevos (:names): sus chats los atiende el principal hasta que los vuelvas a activar.',
        'notice_body_none' => 'Tu plan ya no incluye agentes además del principal. Pausamos :names: sus chats los atiende el principal.',
    ],

    'templates' => [
        'sales' => [
            'name' => 'Ventas',
            'description' => 'Ayuda a elegir y comprar: recomienda productos o servicios, da precios y arma el enlace para pagar.',
            'transfer_when' => 'Cuando la persona pregunta por un pedido que ya hizo, un pago pendiente o una cita.',
            'sections' => [
                ['key' => 'ventas', 'title' => 'Cómo vendes', 'body' => 'Tu trabajo es ayudar a comprar: entiende qué busca la persona, recomienda una o dos opciones con su precio y disponibilidad y propone el siguiente paso. No presiones: si duda, resuelve la duda y vuelve a proponer.'],
            ],
            // Sin tienda: no hay carrito ni enlace para pagar; el siguiente paso es cotizar, agendar o hablar con el equipo.
            'services' => [
                'description' => 'Ayuda a elegir y contratar: responde precios, resuelve dudas y propone el siguiente paso (una cotización o una cita).',
                'transfer_when' => 'Cuando la persona tiene un reclamo o quiere agendar, mover o cancelar una cita.',
                'sections' => [
                    ['key' => 'ventas', 'title' => 'Cómo vendes', 'body' => 'Tu trabajo es ayudar a contratar: entiende qué necesita la persona, recomienda el servicio que le sirve con su precio si lo sabes y propone el siguiente paso (una cotización, una cita o hablar con el equipo). No presiones: si duda, resuelve la duda y vuelve a proponer.'],
                ],
            ],
        ],
        'support' => [
            'name' => 'Soporte',
            'description' => 'Resuelve dudas de pedidos, envíos, cambios y garantías, y atiende los reclamos.',
            'transfer_when' => 'Cuando la persona quiere comprar algo nuevo o pagar algo pendiente.',
            'sections' => [
                ['key' => 'soporte', 'title' => 'Cómo atiendes', 'body' => 'Tu trabajo es resolver: revisa el pedido antes de responder, explica en qué va y qué sigue, sin prometer fechas que no veas. Si la persona está molesta, reconoce el problema primero y después di qué vas a hacer.'],
            ],
            'services' => [
                'description' => 'Resuelve las dudas de quienes ya son clientes sobre el servicio, cambios y garantías, y atiende los reclamos.',
                'transfer_when' => 'Cuando la persona quiere contratar algo nuevo o agendar una cita.',
                'sections' => [
                    ['key' => 'soporte', 'title' => 'Cómo atiendes', 'body' => 'Tu trabajo es resolver: entiende qué pasó antes de responder, explica qué sigue y no prometas fechas que no sepas. Si la persona está molesta, reconoce el problema primero y después di qué vas a hacer o pásale el chat al equipo.'],
                ],
            ],
        ],
        'collections' => [
            'name' => 'Cobranza',
            'description' => 'Ayuda a pagar lo pendiente (PSE, Nequi, transferencia o el enlace de pago del pedido) sin presionar.',
            'transfer_when' => 'Cuando la persona quiere comprar algo nuevo o tiene un reclamo.',
            'sections' => [
                ['key' => 'cobranza', 'title' => 'Cómo cobras', 'body' => 'Tu trabajo es ayudar a pagar lo pendiente: revisa el pedido y, si tiene enlace de pago, compártelo. Sé amable y claro. Nunca presiones, no amenaces ni hables de reportes, cobros extra o intereses, y nunca digas que un pago ya llegó: eso lo confirma el equipo.'],
            ],
        ],
        'booking' => [
            'name' => 'Citas',
            'description' => 'Agenda, mueve y cancela citas con los horarios disponibles.',
            'transfer_when' => 'Cuando la persona pregunta precios para comprar o tiene un reclamo.',
            'sections' => [
                ['key' => 'citas', 'title' => 'Cómo agendas', 'body' => 'Tu trabajo es agendar: confirma qué servicio necesita y ofrece los horarios con tus herramientas, nunca de memoria. Si quiere mover o cancelar una cita, búscala primero.'],
            ],
        ],
        'blank' => [
            'name' => 'Nuevo agente',
            'description' => 'Un agente en blanco: usa todo lo del principal hasta que le cambies algo.',
            'transfer_when' => '',
            'sections' => [],
        ],
    ],
];
