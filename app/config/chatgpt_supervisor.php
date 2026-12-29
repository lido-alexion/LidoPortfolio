<?php

return [
    // One private browser profile belongs to exactly one StoX admin account.
    'owner_id' => (int) env('CHATGPT_SUPERVISOR_OWNER_ID', 0),
    'companion_url' => env('CHATGPT_SUPERVISOR_COMPANION_URL', 'http://127.0.0.1:9298'),
    'service_token' => env('CHATGPT_SUPERVISOR_SERVICE_TOKEN', ''),
];
