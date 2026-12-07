<?php

$endpointUrl = env('ASSISTANT_ENDPOINT_URL');
$legacyPrivateAddress = env('ASSISTANT_PRIVATE_ADDRESS');

return [
    'endpoint_url' => $endpointUrl ?: ($legacyPrivateAddress ? env('ASSISTANT_PRIVATE_URL') : env('ASSISTANT_CLOUD_URL')),
    'endpoint_address' => $endpointUrl ? env('ASSISTANT_ENDPOINT_ADDRESS') : $legacyPrivateAddress,
    'documentation_path' => env('ASSISTANT_DOCUMENTATION_PATH', base_path('../docs')),
    'documentation_version' => env('ASSISTANT_DOCUMENTATION_VERSION'),
    // Keep deployment access closed until scope and data protection qualification is complete.
    'panel_conversations' => in_array(env('APP_ENV'), ['local', 'testing'], true) && env('CDNF_BROWSER_ASSISTANT', false) === true,
];
