<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Business (Meta Cloud API)
    |--------------------------------------------------------------------------
    |
    | Configuración para envío de mensajes via WhatsApp Business Platform.
    | Los templates deben crearse y aprobarse en Meta Business Suite antes de
    | poder usarlos: https://business.facebook.com/
    |
    */

    'enabled' => env('WHATSAPP_ENABLED', false),

    'access_token' => env('WHATSAPP_ACCESS_TOKEN', ''),

    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID', ''),

    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID', ''),

    'api_version' => env('WHATSAPP_API_VERSION', 'v19.0'),

    'api_url' => 'https://graph.facebook.com',

    /*
    | Minutos desde el registro antes de mostrar en /dashboard el aviso
    | "Verifica tu número de WhatsApp". Al registrarse ya se envía el link
    | (en cola, puede tardar unos minutos): así el usuario nuevo no lo pide de nuevo.
    */
    'verification_reminder_delay_minutes' => (int) env('WHATSAPP_VERIFICATION_REMINDER_DELAY', 30),

    /*
    | Minutos que el botón "Verificar mi WhatsApp" queda desactivado después de
    | cada envío del link (incluido el del registro), mientras el mensaje llega.
    */
    'verification_resend_cooldown_minutes' => (int) env('WHATSAPP_VERIFICATION_RESEND_COOLDOWN', 5),

    /*
    | Horario de envío de los avisos de matches (a anunciantes y a solicitantes),
    | en la zona horaria de la app (config app.timezone, UTC por defecto).
    | Desde la hora 'start' (inclusive) hasta la hora 'end' (exclusive, 24 = medianoche).
    | Fuera del horario el job se re-encola hasta la próxima hora 'start'.
    */
    'match_notification_hours' => [
        'start' => (int) env('WHATSAPP_MATCH_HOUR_START', 13),
        'end' => (int) env('WHATSAPP_MATCH_HOUR_END', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook (mensajes entrantes y estados de entrega)
    |--------------------------------------------------------------------------
    |
    | URL a configurar en developers.facebook.com → WhatsApp → Configuración:
    | https://{dominio}/webhook/whatsapp, suscripta al campo "messages".
    | - app_secret: App Secret de la app de Meta (Configuración de la app → Básica),
    |   valida la firma X-Hub-Signature-256 de cada POST.
    | - webhook_verify_token: texto elegido por nosotros, se carga igual en Meta.
    |
    */
    'app_secret' => env('WHATSAPP_APP_SECRET', ''),

    'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Bandeja de entrada (admin)
    |--------------------------------------------------------------------------
    */
    'inbox' => [
        // Mensajes que, enviados solos, dan de baja los avisos por WhatsApp (sin acentos ni mayúsculas)
        'opt_out_keywords' => ['baja', 'stop', 'unsubscribe', 'darme de baja'],

        // Adjuntos más grandes que esto no se descargan (Meta permite hasta 100 MB en video)
        'max_media_bytes' => (int) env('WHATSAPP_INBOX_MAX_MEDIA_BYTES', 16 * 1024 * 1024),

        // Disco privado donde se guardan los adjuntos recibidos
        'media_disk' => 'local',
    ],

    /*
    |--------------------------------------------------------------------------
    | Templates de mensajes
    |--------------------------------------------------------------------------
    |
    | Nombres de los templates aprobados en Meta Business Suite.
    | Cada template tiene una versión por idioma.
    | Formato del código de idioma según Meta: es_AR, es_MX, en_US, etc.
    |
    */
    'templates' => [
        'welcome' => [
            'es' => [
                'name' => env('WHATSAPP_WELCOME_TEMPLATE_ES', 'bienvenida'),
                'language' => env('WHATSAPP_WELCOME_LANGUAGE_ES', 'es_AR'),
            ],
            'en' => [
                'name' => env('WHATSAPP_WELCOME_TEMPLATE_EN', 'welcome'),
                'language' => env('WHATSAPP_WELCOME_LANGUAGE_EN', 'en_US'),
            ],
        ],
        'verify' => [
            'es' => [
                'name' => env('WHATSAPP_VERIFY_TEMPLATE_ES', 'verify_es'),
                'language' => env('WHATSAPP_VERIFY_LANGUAGE_ES', 'es'),
            ],
            'en' => [
                'name' => env('WHATSAPP_VERIFY_TEMPLATE_EN', 'verify_en'),
                'language' => env('WHATSAPP_VERIFY_LANGUAGE_EN', 'en'),
            ],
        ],

        /*
         * Template enviado a propietarios de anuncios cuando una nueva solicitud
         * de búsqueda coincide con su propiedad publicada.
         */
        'match_ad' => [
            'es' => [
                'name' => env('WHATSAPP_MATCH_AD_TEMPLATE_ES', 'matchanuncio'),
                'language' => env('WHATSAPP_MATCH_AD_LANGUAGE_ES', 'es'),
            ],
            'en' => [
                'name' => env('WHATSAPP_MATCH_AD_TEMPLATE_EN', 'matchad'),
                'language' => env('WHATSAPP_MATCH_AD_LANGUAGE_EN', 'en'),
            ],
        ],

        /*
         * Aviso de match con los datos del interesado, para dueños con acceso premium.
         * Variables con nombre: owner_name, name, contact, interest.
         * Botón URL dinámico: /dashboard/matches/listing/{{1}} (ID del anuncio).
         */
        'match_ad_contact' => [
            'es' => [
                'name' => env('WHATSAPP_MATCH_CONTACT_TEMPLATE_ES', 'coincidencia_anuncio'),
                'language' => env('WHATSAPP_MATCH_CONTACT_LANGUAGE_ES', 'es'),
            ],
            'en' => [
                'name' => env('WHATSAPP_MATCH_CONTACT_TEMPLATE_EN', 'match_contact'),
                'language' => env('WHATSAPP_MATCH_CONTACT_LANGUAGE_EN', 'en'),
            ],
        ],

        /*
         * Aviso de match sin datos de contacto, para dueños sin acceso premium.
         * Variables con nombre: owner_name, name, interest. Mismo botón que match_ad_contact.
         */
        'match_ad_notice' => [
            'es' => [
                'name' => env('WHATSAPP_MATCH_NOTICE_TEMPLATE_ES', 'coincidencia_aviso'),
                'language' => env('WHATSAPP_MATCH_NOTICE_LANGUAGE_ES', 'es'),
            ],
            'en' => [
                'name' => env('WHATSAPP_MATCH_NOTICE_TEMPLATE_EN', 'match_notice'),
                'language' => env('WHATSAPP_MATCH_NOTICE_LANGUAGE_EN', 'en'),
            ],
        ],

        /*
         * Aviso al dueño de una solicitud cuando se publica (o importa) un anuncio que coincide.
         * Variables con nombre: name, search, listing, price.
         * Botones URL dinámicos: /a/{{1}} (ID del anuncio) y /dashboard/requests/{{1}} (ID de la solicitud).
         */
        'new_listing_match' => [
            'es' => [
                'name' => env('WHATSAPP_NEW_LISTING_TEMPLATE_ES', 'nuevo_inmueble'),
                'language' => env('WHATSAPP_NEW_LISTING_LANGUAGE_ES', 'es'),
            ],
            'en' => [
                'name' => env('WHATSAPP_NEW_LISTING_TEMPLATE_EN', 'new_listing_match'),
                'language' => env('WHATSAPP_NEW_LISTING_LANGUAGE_EN', 'en'),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    */
    'logging' => env('WHATSAPP_LOGGING', true),

];
