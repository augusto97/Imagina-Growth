<?php

/*
 * «Negocio listo por oficio» (0.89.0, docs/diseno/se-mantiene-solo.md §5): lo que arma el servidor al comparar un oficio con lo que
 * el negocio ya tiene (App\Domain\Onboarding\Kits). Los textos de cada oficio están en resources/kits/*.json y los de las pantallas,
 * en la SPA (resources/js/locales/es-CO/kits.json).
 */
return [
    'agent' => [
        'tone' => 'Personalidad',
        'tone_text' => ':style, :address, :emojis y :length.',
        'style' => ['warm' => 'Cercano', 'professional' => 'Profesional', 'cheerful' => 'Alegre', 'direct' => 'Directo'],
        'address' => ['tu' => 'trata de tú', 'usted' => 'trata de usted'],
        'emojis' => ['none' => 'sin emojis', 'few' => 'con pocos emojis', 'some' => 'con algunos emojis'],
        'length' => ['short' => 'con respuestas cortas', 'normal' => 'con respuestas de largo normal', 'detailed' => 'con respuestas detalladas'],
        'scope' => 'De qué temas habla',
        'scope_text' => 'Atiende solo temas de :scope. Lo demás lo dice con amabilidad y vuelve al tema.',
        'skills' => 'Lo que no usa',
        'skills_text' => 'Queda apagado lo que un negocio como el tuyo no usa: :list. Lo demás sigue prendido.',
        'skills_off' => ['cart' => 'armar carritos de compra', 'loyalty' => 'los puntos', 'booking' => 'la agenda de citas', 'qualification' => 'las preguntas para calificar contactos'],
    ],

    // Cómo se llama cada renglón de lo que trae una cosa.
    'detail' => [
        'when' => 'Cuándo',
        'steps' => 'Qué hace',
        'cautions' => 'Cuidado con',
        'handoff' => 'Pasa a una persona',
        'hint' => 'Qué responder',
        'when_label' => 'La pone cuando',
        'options' => 'Opciones',
        'fill' => 'La IA lo llena con',
        'filled_by' => 'Quién lo llena',
        'sensitive' => 'Tu equipo. Es un dato sensible y la IA no lo guarda.',
        'stages' => 'Etapas',
        'replaces' => 'Reemplaza a',
        'duration' => 'Dura',
        'minutes' => ':n minutos',
        'place' => 'Dónde',
        'places' => ['onsite' => 'En tu local', 'online' => 'En línea', 'phone' => 'Por teléfono', 'whatsapp' => 'Por WhatsApp'],
        'offer_when' => 'El agente lo ofrece si',
        'channels' => ['whatsapp' => 'WhatsApp', 'email' => 'Asunto del correo', 'sms' => 'SMS'],
        'customer' => 'El cliente escribe',
        'must' => 'Debe',
        'must_not' => 'No debe',
        'ends' => 'Termina',
        'with_person' => 'Con el chat en manos de una persona',
    ],

    'full' => [
        'sections' => 'No cabe: las instrucciones van hasta :max secciones y :chars letras.',
        'procedures' => 'No cabe: ya tienes las :max situaciones que se pueden guardar.',
        'faqs' => 'No cabe: tu plan permite :max fuentes en lo que sabe el agente.',
        'labels' => 'No cabe: el agente usa hasta :max etiquetas.',
        'fields' => 'No cabe: se pueden guardar hasta :max datos por persona.',
        'tests' => 'No cabe: se pueden guardar hasta :max pruebas.',
    ],

    'skip' => [
        'module' => 'Tu plan no incluye :module.',
        'store' => 'Es para tiendas en línea y tu web no tiene una.',
        'orders' => 'Usa los pedidos o los cupones de la tienda, y los de la tuya no llegan aquí.',
        'sibling' => 'Ya tienes «:name», que hace lo mismo.',
    ],

    // Lo que conviene saber de una parte o de una cosa.
    'notices' => [
        'faqs_live' => 'Tu agente ya responde: estas respuestas quedan en «Por revisar» y entran cuando las apruebes.',
        'section_own' => 'Ya tienes una sección con ese tema y se queda la tuya. Esta es la del oficio, por si quieres sumarle algo.',
        'same_as' => 'Ya tienes «:name» para lo mismo y se queda la tuya. Esta es la del oficio, por si quieres sumarle algo.',
        'label_used' => 'Tu equipo ya la usa: se deja con ese nombre.',
        'pipeline_custom' => 'Tu embudo tiene tus propias etapas y no se cambia. Estas son las del oficio, por si te sirve alguna.',
        'pipeline_in_use' => 'Ya tienes personas en etapas que este no tiene, así que se queda el tuyo.',
        'pipeline_people' => 'Tu embudo ya tiene personas. Si eliges esta parte, cambian los nombres de las etapas y cada persona sigue en la suya.',
    ],

    // Por qué el agente pregunta algo en «Por revisar».
    'why' => [
        'answers' => 'Con este dato responde «:question».',
        'profile' => 'Lo necesita para responderles a tus clientes.',
        'confirm' => 'La dejó lista tu oficio. Revísala antes de que la use.',
    ],

    'errors' => [
        'unknown' => 'Ese oficio no existe.',
        'busy' => 'Ya se está aplicando en otra pantalla. Espera unos segundos y vuelve a intentarlo.',
        'part' => 'No se pudo guardar. Vuelve a intentarlo; lo demás quedó listo.',
        'undo_part' => 'No se pudo quitar. Vuelve a intentarlo.',
        'not_applied' => 'Este oficio no está aplicado, así que no hay nada que deshacer.',
        'too_late' => 'Ya pasaron los :days días para deshacerlo. Puedes quitar a mano lo que no te sirva.',
    ],
];
