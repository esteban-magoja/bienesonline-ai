<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Email Translations - English
    |--------------------------------------------------------------------------
    |
    | Translations for emails and notifications
    |
    */

    'property_match' => [
        'subject' => 'New property for your search',
        'greeting' => 'Hello :name!',
        'intro' => 'A property that matches your search request was just listed.',
        'request_title' => 'Your request',
        'property_details' => 'The property',
        'match_score' => 'Match',
        'match_reasons' => 'Why it matches your request',
        'reasons' => [
            'property_type' => 'It is the type of property you are looking for',
            'transaction_type' => 'It is the operation you are looking for',
            'price' => 'The price is within your budget',
            'city' => 'It is in the city you chose',
            'state' => 'It is in the state/province you chose',
            'bedrooms' => 'It has the bedrooms you asked for',
            'bathrooms' => 'It has the bathrooms you asked for',
            'area' => 'It has the area you asked for',
        ],
        'bedrooms' => '{1} 1 bedroom|[2,*] :count bedrooms',
        'bathrooms' => '{1} 1 bathroom|[2,*] :count bathrooms',
        'view_property' => 'View property',
        'view_all_matches' => 'View all matches',
        'unsubscribe' => 'You are receiving this email because you have an active search request. If you are no longer interested, you can deactivate it from your dashboard.',
    ],

    'property_match_ad' => [
        'subject' => 'New requests match your published listings',
        'greeting' => 'Hello :name!',
        'intro' => 'There are new search requests that match listings you have published.',
        'details' => 'Go to your dashboard to see who is looking for properties like yours.',
        'view_matches' => 'View matches',
        'footer' => 'We send you at most one notice per day with new matches.',
    ],

    'message_received' => [
        'subject' => 'New message about your property',
        'greeting' => 'Hello :name!',
        'intro' => 'You have received a new message about your property:',
        'property' => 'Property',
        'from' => 'From',
        'message' => 'Message',
        'reply' => 'Reply',
        'view_property' => 'View Property',
        'footer' => 'You can reply directly from your dashboard.',
    ],

    'welcome' => [
        'subject' => 'Welcome to our platform',
        'greeting' => 'Hello :name!',
        'intro' => 'Thank you for signing up to our real estate platform.',
        'get_started' => 'Get Started',
        'features_title' => 'What you can do:',
        'feature_search' => 'Search properties with AI',
        'feature_publish' => 'Publish your properties',
        'feature_requests' => 'Create search requests',
        'feature_matches' => 'Receive automatic matches',
        'footer' => 'If you have any questions, feel free to contact us.',
    ],

    'common' => [
        'hello' => 'Hello',
        'regards' => 'Regards',
        'team' => 'The team at',
        'trouble_clicking' => 'If you\'re having trouble clicking the ":action" button, copy and paste the URL below into your web browser:',
        'all_rights_reserved' => 'All rights reserved.',
    ],
];
