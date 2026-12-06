<?php

return [
    'cloud_url' => env('ASSISTANT_CLOUD_URL'),
    'private_url' => env('ASSISTANT_PRIVATE_URL'),
    'private_address' => env('ASSISTANT_PRIVATE_ADDRESS'),
    'documentation_path' => env('ASSISTANT_DOCUMENTATION_PATH', base_path('../docs')),
    'documentation_version' => env('ASSISTANT_DOCUMENTATION_VERSION'),
];
