<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Notifications Translations - English
    |--------------------------------------------------------------------------
    |
    | Translations for notifications system
    |
    */

    'title' => 'Notifications',
    'description' => 'View your current notifications',
    'back_to_dashboard' => 'Back to Dashboard',
    'no_notifications' => 'No Notifications',
    'mark_as_read' => 'Mark as Read',
    'mark_all_read' => 'Mark All as Read',
    'delete' => 'Delete',
    'delete_all' => 'Delete All',
    'unread' => 'Unread',
    'all' => 'All',
    'empty_state' => 'You have no notifications',

    /*
    | Variables for the WhatsApp match templates (match_contact / match_notice).
    | Meta does not allow line breaks inside variables: single-line texts only.
    */
    'whatsapp_match' => [
        'interest' => ':type for :transaction',
        'location' => 'in :location',
        'budget_max' => 'up to :amount',
        'budget_min' => 'from :amount',
        'budget_range' => 'between :min and :max',
        'unknown_name' => 'someone',
        'not_provided' => 'Not provided',
        'price_on_request' => 'Price on request',
        'requester_fallback' => 'there',
        'owner_fallback' => 'there',
    ],
];
