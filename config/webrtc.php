<?php

return [

    /*
    |--------------------------------------------------------------------------
    | STUN servers
    |--------------------------------------------------------------------------
    |
    | Used so the browsers can discover their public addresses. Comma-separated.
    | Media still flows directly between the doctor and the patient.
    |
    */
    'stun_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('WEBRTC_STUN_URLS', 'stun:stun.l.google.com:19302'))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Optional TURN server
    |--------------------------------------------------------------------------
    |
    | Needed when a network blocks a direct peer connection. Leave empty to
    | connect with STUN only. Point these at a TURN server you operate.
    |
    */
    'turn_url' => env('WEBRTC_TURN_URL'),
    'turn_username' => env('WEBRTC_TURN_USERNAME'),
    'turn_credential' => env('WEBRTC_TURN_CREDENTIAL'),

];
