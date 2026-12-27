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
            'why' => 'Ahora no hay por dónde escribirles a tus clientes.',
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
        // Los avisos del banco (0.96.0): los que falta confirmar, y el que no se sabe leer.
        'bank_payments' => [
            'title' => '{1} 1 pago del banco por confirmar|[2,*] :count pagos del banco por confirmar',
            'why' => '{1} Llegaron :amount. Quien pagó sigue esperando que le confirmes.|[2,*] Quienes pagaron siguen esperando que les confirmes.',
            'action' => '{1} Ver el pago|[2,*] Ver los pagos',
        ],
        'bank_teach' => [
            'title' => 'Enséñanos a leer un aviso de tu banco',
            'why' => 'Toca el valor y quién pagó, y los siguientes se leen solos.',
            'action' => 'Enseñar',
        ],
        // Los casos (0.91.0): lo que se venció sin resolver, y lo que se vence hoy.
        'cases_late' => [
            'title' => '{1} 1 caso se venció sin resolver|[2,*] :count casos se vencieron sin resolver',
            'why' => '{1} El :number era para el :day. Respóndelo hoy o dale más tiempo: tu cliente sigue esperando.|[2,*] El más viejo era para el :day. Respóndelos hoy o dales más tiempo: tus clientes siguen esperando.',
            'why_today' => '{1} Hoy se vence 1 más.|[2,*] Hoy se vencen :count más.',
            'action' => '{1} Ver el caso|[2,*] Ver los casos',
        ],
        'cases_today' => [
            'title' => '{1} 1 caso se vence hoy|[2,*] :count casos se vencen hoy',
            'why' => '{1} Es el :number. Si hoy no alcanzas, dale más tiempo y cuéntale por qué.|[2,*] Si hoy no alcanzas con alguno, dale más tiempo y cuéntale por qué a tu cliente.',
            'action' => '{1} Ver el caso|[2,*] Ver los casos',
        ],
        'contact_leads' => [
            'title' => '{1} 1 posible cliente por atender hoy|[2,*] :count posibles clientes por atender hoy',
            'why' => 'Entre más pronto les respondes, más se deciden por ti.',
            'action' => 'Ver a quiénes',
        ],
        'agent_actions' => [
            'title' => '{1} 1 acción de tu agente dejó de funcionar|[2,*] :count acciones de tu agente dejaron de funcionar',
            'why' => 'El sistema al que llama no contesta bien. Mientras tanto, la IA le dice al cliente que ahora no puede y le ofrece a una persona.',
            'action' => 'Ver qué revisar',
        ],
        'agent_questions' => [
            'title' => '{1} Tu agente tiene 1 pregunta para ti|[2,*] Tu agente tiene :count preguntas para ti',
            'why' => '«:question»',
            'why_asked' => '«:question» Se la hicieron :asks veces.',
            'action' => 'Contestar aquí',
        ],
        // Muchos escriben por lo mismo (0.93.0): el título y desde cuándo los dice el problema (`ChatIncident::title`).
        'incident' => [
            'why' => 'Respóndeles a todos o dile al agente qué contestar mientras se arregla.',
            // Con el agente apagado o sin IA no hay a quién decirle.
            'whyTeam' => 'Respóndeles a todos desde la bandeja.',
            'action' => 'Ver los chats',
        ],
        // Lo que más frena al agente (0.89.0, §6): «no sabe tus tiempos de entrega» o, sin nombre, «no sabe responder «¿…?»».
        'agent_friction' => [
            'title' => '{1} En 1 chat la IA se quedó sin respuesta: no sabe :about|[2,*] En :count chats la IA se quedó sin respuesta: no sabe :about',
            'action' => 'Contestar aquí',
        ],
        'agent_friction_passed' => [
            'title' => '{1} 1 chat pasó a tu equipo porque la IA no sabe :about|[2,*] :count chats pasaron a tu equipo porque la IA no sabe :about',
            'action' => 'Contestar aquí',
        ],
        'agent_friction_again' => [
            'title' => '{1} Ya le enseñaste :about, y 1 chat más se quedó sin respuesta|[2,*] Ya le enseñaste :about, y :count chats más se quedaron sin respuesta',
            'why' => 'Revisa lo que le enseñaste: puede que no alcance a contestar lo que preguntan.',
            'action' => 'Revisar la respuesta',
        ],
        'agent_slots' => [
            'title' => '{1} 1 persona pidió cita para «:name» y no había espacio|[2,*] :count personas pidieron cita para «:name» y no había espacio',
            'why' => 'Abre más horas o suma a alguien que atienda, y la IA ofrece esos espacios.',
            'why_price' => 'Cada cita vale :amount. Abre más horas o suma a alguien que atienda, y la IA ofrece esos espacios.',
            'action' => 'Ver los horarios',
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

    // Lo que más frena al agente: de qué se trata si el asunto no tiene nombre, y qué hay listo para contestarlo.
    'friction' => [
        'reply' => 'responder «:question»',
        'to_reply' => 'a responder «:question»',
        'why_ready' => 'Tu equipo ya lo respondió en esos chats: revísalo, guárdalo y la IA contesta sola.',
        'why_differ' => 'Tu equipo lo ha respondido de formas distintas: dile cuál es la correcta y la IA contesta sola.',
        'why_plain' => 'Contéstalo una vez y la próxima vez la IA responde sola.',
    ],

    // Lo que podría traer una estrategia por prender: «Hubo 37 carritos abandonados por $4.200.000. Con que compre el 5 %, serían unos $210.000».
    'potential' => [
        'why' => ':stake Con que compre el :rate, serían unos :amount.',
        'basis' => ':stake Contamos con que compre el :rate.',
    ],

    // Las recomendaciones usan su propio título; aquí, el motivo y las que se dicen de otra forma en una línea.
    'insights' => [
        'why' => 'Calculamos que hay unos :amount en juego.',
        'why_plain' => 'Lo vimos en tus datos de esta semana.',
        'valuable_at_risk' => [
            'title' => '{1} 1 cliente valioso lleva más de lo normal sin comprar|[2,*] :count clientes valiosos llevan más de lo normal sin comprar',
            'why' => 'Han comprado :amount en total. Un mensaje a tiempo los trae de vuelta.',
        ],
    ],

    'actions' => [
        'campaign' => 'Dejar lista la campaña',
        'flow' => 'Prender',
        'insight' => 'Ver la recomendación',
    ],

    'when' => [
        'today' => 'hoy a las :time',
        'tomorrow' => 'mañana a las :time',
        'day' => 'el :day a las :time',
    ],

    'and' => 'y',

    // La hoja del arreglo (§2.4): lo que sirve para cualquiera.
    'fix' => [
        'approve' => 'Aprobar',
        'edit' => 'Cambiar',
        // No es la aprobación de una campaña (0.94.0): se la deja a alguien que sí puede hacerlo.
        'request' => 'Dejársela a quien administra',
        'see' => 'Ver qué pasó',
        'requested' => [
            'notice' => ':name te dejó algo para revisar: :title',
            'done' => 'Listo: le avisamos a quien administra el negocio para que lo revise.',
        ],
        'errors' => [
            'elsewhere' => 'Esto se arregla en su propia pantalla: ábrela con el botón del punto.',
            'busy' => 'Alguien de tu equipo lo está preparando ahora. Inténtalo en unos segundos.',
            'nothing_to_undo' => 'Esto ya no se puede deshacer desde aquí.',
            'input' => 'Ese dato no sirve aquí. Revísalo e inténtalo de nuevo.',
        ],

        'answer' => [
            'title' => 'Enséñale a tu agente',
            'teach' => 'Enseñárselo',
            'handoff' => 'Que lo atienda mi equipo',
            'elsewhere' => 'Guardarla en otro lugar',
            'kept' => [
                'faq' => 'Queda en sus preguntas frecuentes y la usa desde ya.',
                'lesson' => 'Queda como una regla y la sigue desde ya.',
                'profile' => 'Queda en la ficha de tu negocio y la usa desde ya.',
            ],
            'done' => [
                'faq' => 'Listo: tu agente ya lo sabe.',
                'lesson' => 'Listo: tu agente ya sigue esa regla.',
                'profile' => 'Listo: quedó en la ficha de tu negocio.',
                'handoff' => 'Listo: cuando le pregunten eso, pasa el chat a tu equipo.',
            ],
            'see_knows' => 'Ver lo que sabe',
            'see_rules' => 'Ver sus reglas',
            'next' => 'Contestar la siguiente',
            'try' => 'Probarla con esos chats',
            'gone' => 'Esta pregunta ya tiene respuesta.',
        ],

        'flow' => [
            'title' => 'Prende «:name»',
            'stake' => 'En juego',
            'about' => 'Unos :amount',
            'see' => 'Ver cómo quedó',
            'done' => 'Listo: «:name» ya está funcionando.',
            'waiting' => 'Listo: «:name» empieza sola cuando Meta apruebe sus mensajes.',
            'undone' => 'Quedó en pausa. Puedes volver a prenderla cuando quieras.',
            'on' => 'Ya está prendida.',
            'attention' => 'Ya está prendida, pero necesita que la revises.',
            'open' => 'Abrirla',
            'soon' => 'Todavía no está disponible para tu negocio.',
            'plans' => 'Ver planes',
            'paused' => 'La tenías en pausa: sigue donde iba, y no envía lo que debía salir hace días.',
            'meta' => '{1} Usa 1 mensaje de WhatsApp que Meta debe aprobar. Se lo enviamos al prenderla y empieza sola cuando lo apruebe.|[2,*] Usa :count mensajes de WhatsApp que Meta debe aprobar. Se los enviamos al prenderla y empieza sola cuando los apruebe.',
        ],
    ],

    // La campaña lista para aprobar.
    'campaign' => [
        'title' => [
            'email' => 'Un correo para :about',
            'whatsapp' => 'Un WhatsApp para :about',
        ],
        'about' => [
            'away' => 'quienes dejaron de comprar',
            'away_services' => 'quienes dejaron de venir',
        ],
        'closing' => 'Gracias por acompañarnos. Si necesitas algo, responde a este correo y te ayudamos.',
        'open' => 'Abrir la campaña',
        // En este negocio toda campaña necesita aprobación, y quien la ve no es quien aprueba (0.94.0).
        'ask' => 'Prepararla y pedir la aprobación',
        'group' => 'Ver el grupo',
        'channel' => [
            'label' => 'Por dónde',
            'email' => 'Correo',
            'whatsapp' => 'WhatsApp',
            'by_email' => 'por correo',
            'by_whatsapp' => 'por WhatsApp',
            'address_email' => 'correo',
            'address_whatsapp' => 'WhatsApp',
        ],
        'people' => [
            'label' => 'Le llega a',
            'value' => '{0} Nadie|{1} 1 persona|[2,*] :count personas',
            'about' => 'Unas :count personas',
            'of' => 'De :total del grupo, :reasons.',
        ],
        // Quiénes quedan fuera: «De 49 del grupo, 2 no aceptaron recibir promociones por correo y 1 se dio de baja».
        'out' => [
            'no_consent' => '{1} 1 no aceptó recibir promociones :channel|[2,*] :count no aceptaron recibir promociones :channel',
            'no_address' => '{1} 1 no tiene :address|[2,*] :count no tienen :address',
            'unsubscribed' => '{1} 1 se dio de baja|[2,*] :count se dieron de baja',
            'suppressed' => '{1} a 1 no se le puede escribir porque rebotó, se quejó o te bloqueó|[2,*] a :count no se les puede escribir porque rebotaron, se quejaron o te bloquearon',
            'excluded_registry' => '{1} 1 pidió al Estado no recibir promociones|[2,*] :count pidieron al Estado no recibir promociones',
            'not_customer' => '{1} 1 no es cliente (es del equipo, proveedor o familia)|[2,*] :count no son clientes (son del equipo, proveedores o familia)',
            'open_complaint' => '{1} 1 tiene una queja sin resolver|[2,*] :count tienen una queja sin resolver',
            'open_case' => '{1} 1 tiene un reclamo abierto|[2,*] :count tienen un reclamo abierto',
            'contact_blocked' => '{1} 1 está bloqueado|[2,*] :count están bloqueados',
            'channel_unavailable' => 'el canal no está conectado',
            'quality_low' => 'Meta frenó las campañas de tu número',
            'unofficial_marketing' => 'tu conexión de WhatsApp no envía promociones',
            'other' => '{1} 1 no lo recibe por otro motivo|[2,*] :count no lo reciben por otros motivos',
        ],
        'cost' => [
            'label' => 'Cuesta',
            'your_plan' => 'Según tu plan de correo',
            'under' => 'Menos de :amount',
            'missing' => 'No tenemos la tarifa de Meta de algún país de este grupo: puede costar un poco más.',
        ],
        'when' => [
            'label' => 'Sale',
            'soon' => 'Unos minutos después de aprobarla',
            'outside_hours' => 'A esta hora no se pueden enviar promociones.',
            'sunday' => 'Los domingos no se envían promociones.',
            'holiday' => 'Es festivo y no se envían promociones.',
            'date' => 'Con tiempo para que alcancen a verla.',
        ],
        'notes' => [
            'ai' => 'El texto lo escribió la IA para tu negocio. Léelo antes de aprobar.',
            'changed' => 'Cuando lo vimos eran :before personas; hoy el grupo tiene :now.',
            'later' => '{1} A 1 persona le llega después, cuando se le pueda escribir.|[2,*] A :count personas les llega después, cuando se les pueda escribir.',
            'later_recent' => '{1} A 1 persona le llega unos días después, porque ya recibió un mensaje hace poco.|[2,*] A :count personas les llega unos días después, porque ya recibieron un mensaje hace poco.',
            'meta_limit' => 'Meta te deja escribirles a :count personas al día, así que sale repartida en :days días.',
            'warmup' => 'Tu correo es nuevo y sube de a poco para no caer en spam: termina de salir en :days días.',
        ],
        'blocked' => [
            'gone' => 'Esto ya no hace falta: cambió desde que lo vimos.',
            'exists' => 'Ya hay una campaña para esta fecha: «:name».',
            'no_channel' => 'Falta por dónde enviarla: conecta WhatsApp o un correo.',
            'empty' => 'El grupo quedó vacío: ya no hay a quién escribirle.',
            'nobody' => 'Hoy no se le puede escribir a nadie de este grupo: :reasons.',
        ],
        // Por WhatsApp solo sale un mensaje que Meta ya aprobó.
        'meta' => [
            'missing' => 'Para enviar una promoción por WhatsApp, Meta tiene que aprobar antes el mensaje. Este todavía no se lo has enviado.',
            'submit' => 'Enviárselo a Meta',
            'pending' => 'Meta está revisando este mensaje. Suele tardar de unos minutos a un día; cuando lo apruebe, puedes enviarlo desde aquí.',
            'see' => 'Ver el mensaje',
            'sent' => 'Se lo enviamos a Meta. Cuando lo apruebe, vuelve aquí y aprueba la campaña.',
            'approved' => 'Meta ya lo aprobó: la campaña quedó lista para aprobar.',
            'failed' => 'No pudimos enviárselo a Meta. Revisa la conexión de tu WhatsApp e inténtalo de nuevo.',
        ],
        'approved' => 'Lista: sale :when para :who.',
        'drafted' => 'Quedó como borrador con todo puesto. Cámbiala y apruébala cuando esté lista.',
        'undone' => 'Listo: no se le envía a nadie.',
        'errors' => [
            'undo' => 'Ya empezó a salir o alguien la cambió. Ábrela en Campañas para detenerla.',
        ],
    ],
];
