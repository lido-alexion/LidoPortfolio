<?php

return [
    'enabled' => (bool) env('GOOGLE_OIDC_ENABLED', false),
    'client_id' => env('GOOGLE_OIDC_CLIENT_ID'),
    'allowed_issuers' => ['https://accounts.google.com', 'accounts.google.com'],
    'jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs',
    'max_token_age_seconds' => 300,
];
