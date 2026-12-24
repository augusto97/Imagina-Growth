<?php

/*
 * «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2): lo que dice cada punto en el Inicio, en el resumen de la mañana y en «Pregúntale
 * a la IA». Título: qué pasa, con su cifra. Motivo: por qué importa, en una línea. Botón: lo que hace. Sirven para cualquier negocio.
 */
return [
    'points' => [
        'connect_site' => [
            'title' => 'Conecta tu web',
            'why' => 'Con tu web conectada sabemos quién te compra o te escribe, y a quién conviene buscar.',
            'action' => 'Conectar mi web',
        ],
        'import_failed' => [
            'title' => 'Tu historial dejó de llegar',
            'why' => 'Sin él no sabemos quiénes son tus clientes ni cuánto te han comprado.',
            'action' => 'Ver qué pasó',
        ],
        'connect_channel' => [
            'title' => 'Conecta WhatsApp o tu correo',
            'why' => 'Todavía no hay por dónde escribirles a tus clientes.',
            'action' => 'Conectar',
        ],
        'reply_conversations' => [
            'title' => '{1} 1 persona espera tu respuesta|[2,*] :count personas esperan tu respuesta',
            'why' => 'Quien espera mucho termina comprando en otra parte.',
            'action' => 'Ir a las conversaciones',
        ],
        'payments_review' => [
            'title' => '{1} 1 pago por revisar|[2,*] :count pagos por revisar',
            'why' => 'Llegó un valor distinto al que cobraste o pagaron dos veces. Míralo antes de entregar.',
            'action' => '{1} Ver el pago|[2,*] Ver los pagos',
        ],
        'payments_unpaid' => [
            'title' => '{1} 1 cobro sin pagar|[2,*] :count cobros sin pagar',
            'why' => 'En total, :amount. Un recordatorio a tiempo ayuda a que paguen.',
            'action' => '{1} Ver el cobro|[2,*] Ver los cobros',
        ],
        'contact_leads' => [
            'title' => '{1} 1 posible cliente por atender hoy|[2,*] :count posibles clientes por atender hoy',
            'why' => 'Quien recibe respuesta pronto compra más.',
            'action' => 'Ver a quiénes',
        ],
        'agent_questions' => [
            'title' => '{1} Tu agente tiene 1 pregunta para ti|[2,*] Tu agente tiene :count preguntas para ti',
            'why' => '«:question»',
            'why_asked' => '«:question» Se la hicieron :asks veces.',
            'action' => 'Contestar aquí',
        ],
        'agent_gaps' => [
            'title' => '{1} Tu agente no supo responder 1 pregunta|[2,*] Tu agente no supo responder :count preguntas',
            'why' => 'Escribe la respuesta una vez y la próxima vez contesta él.',
            'action' => 'Ver qué preguntaron',
        ],
        'agent_review' => [
            'title' => '{1} Tu agente aprendió 1 cosa y espera tu visto bueno|[2,*] Tu agente aprendió :count cosas y espera tu visto bueno',
            'why' => 'No las usa con tus clientes hasta que las apruebes.',
            'action' => 'Revisar',
        ],
        'strategy_attention' => [
            'title' => '{1} «:name» necesita tu atención|[2,*] :count estrategias necesitan tu atención',
            'action' => 'Ver qué pasó',
        ],
        'activate_strategy' => [
            'title' => 'Prende «:name»',
            'action' => 'Prender',
        ],
    ],

    // Las recomendaciones usan su propio título; aquí, el motivo y las que se dicen de otra forma en una línea.
    'insights' => [
        'why' => 'Calculamos que hay unos :amount en juego.',
        'why_plain' => 'Lo vimos en tus datos de esta semana.',
        'valuable_customers_at_risk' => [
            'title' => '{1} 1 cliente valioso lleva más de lo normal sin comprar|[2,*] :count clientes valiosos llevan más de lo normal sin comprar',
            'why' => 'Han comprado :amount en total. Un mensaje a tiempo los trae de vuelta.',
        ],
    ],

    'actions' => [
        'campaign' => 'Dejar lista la campaña',
        'flow' => 'Prender',
        'insight' => 'Ver la recomendación',
    ],
];
