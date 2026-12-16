<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Notifications Translations - Spanish
    |--------------------------------------------------------------------------
    |
    | Traducciones para el sistema de notificaciones
    |
    */

    'title' => 'Notificaciones',
    'description' => 'Ver tus notificaciones actuales',
    'back_to_dashboard' => 'Volver al Panel',
    'no_notifications' => 'Sin Notificaciones',
    'mark_as_read' => 'Marcar como Leído',
    'mark_all_read' => 'Marcar Todas como Leídas',
    'delete' => 'Eliminar',
    'delete_all' => 'Eliminar Todas',
    'unread' => 'No Leídas',
    'all' => 'Todas',
    'empty_state' => 'No tienes notificaciones',

    /*
    | Variables de las plantillas de WhatsApp de match (coincidencia_anuncio / coincidencia_aviso).
    | Meta no admite saltos de línea en las variables: textos de una sola línea.
    */
    'whatsapp_match' => [
        'interest' => ':type en :transaction',
        'location' => 'en :location',
        'budget_max' => 'hasta :amount',
        'budget_min' => 'desde :amount',
        'budget_range' => 'entre :min y :max',
        'unknown_name' => 'una persona',
        'not_provided' => 'No informado',
        'price_on_request' => 'Consultar',
        'requester_fallback' => 'usuario',
        'owner_fallback' => 'anunciante',
    ],
];
