<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Email Translations - Spanish
    |--------------------------------------------------------------------------
    |
    | Traducciones para emails y notificaciones
    |
    */

    'property_match' => [
        'subject' => 'Nuevo inmueble para tu búsqueda',
        'greeting' => '¡Hola :name!',
        'intro' => 'Se publicó un inmueble que coincide con tu solicitud de búsqueda.',
        'request_title' => 'Tu solicitud',
        'property_details' => 'El inmueble',
        'match_score' => 'Coincidencia',
        'match_reasons' => 'Por qué coincide con tu solicitud',
        'reasons' => [
            'property_type' => 'Es el tipo de inmueble que buscas',
            'transaction_type' => 'Es la operación que buscas',
            'price' => 'El precio está dentro de tu presupuesto',
            'city' => 'Está en la ciudad que elegiste',
            'state' => 'Está en la provincia que elegiste',
            'bedrooms' => 'Tiene los dormitorios que pediste',
            'bathrooms' => 'Tiene los baños que pediste',
            'area' => 'Tiene la superficie que pediste',
        ],
        'bedrooms' => '{1} 1 dormitorio|[2,*] :count dormitorios',
        'bathrooms' => '{1} 1 baño|[2,*] :count baños',
        'view_property' => 'Ver inmueble',
        'view_all_matches' => 'Ver todas las coincidencias',
        'unsubscribe' => 'Recibes este email porque tienes una solicitud de búsqueda activa. Si ya no te interesa, puedes desactivarla desde tu panel.',
    ],

    'property_match_ad' => [
        'subject' => 'Nuevas solicitudes coinciden con tus anuncios publicados',
        'greeting' => '¡Hola :name!',
        'intro' => 'Hay nuevas solicitudes de búsqueda que coinciden con anuncios que tienes publicados.',
        'details' => 'Ingresa a tu panel para ver qué personas están buscando propiedades como las tuyas.',
        'view_matches' => 'Ver coincidencias',
        'footer' => 'Te enviamos como máximo un aviso por día con las nuevas coincidencias.',
    ],

    'message_received' => [
        'subject' => 'Nuevo mensaje sobre tu propiedad',
        'greeting' => '¡Hola :name!',
        'intro' => 'Has recibido un nuevo mensaje sobre tu propiedad:',
        'property' => 'Propiedad',
        'from' => 'De',
        'message' => 'Mensaje',
        'reply' => 'Responder',
        'view_property' => 'Ver Propiedad',
        'footer' => 'Puedes responder directamente desde tu panel de control.',
    ],

    'welcome' => [
        'subject' => 'Bienvenido a nuestra plataforma',
        'greeting' => '¡Hola :name!',
        'intro' => 'Gracias por registrarte en nuestra plataforma inmobiliaria.',
        'get_started' => 'Comenzar',
        'features_title' => 'Qué puedes hacer:',
        'feature_search' => 'Buscar propiedades con IA',
        'feature_publish' => 'Publicar tus propiedades',
        'feature_requests' => 'Crear solicitudes de búsqueda',
        'feature_matches' => 'Recibir coincidencias automáticas',
        'footer' => 'Si tienes alguna pregunta, no dudes en contactarnos.',
    ],

    'common' => [
        'hello' => 'Hola',
        'regards' => 'Saludos',
        'team' => 'El equipo de',
        'trouble_clicking' => 'Si tienes problemas haciendo clic en el botón ":action", copia y pega la siguiente URL en tu navegador:',
        'all_rights_reserved' => 'Todos los derechos reservados.',
    ],
];
