<?php

$environment = env('APP_ENV');

return [
    'documentation_path' => env('ASSISTANT_DOCUMENTATION_PATH', base_path('../docs')),
    'documentation_version' => env('ASSISTANT_DOCUMENTATION_VERSION'),
    // Use the fixture override in tests and keep deployed environments behind the release gate.
    'panel_conversations' => in_array($environment, ['local', 'testing'], true)
        && env('CDNF_BROWSER_ASSISTANT', $environment === 'local') === true,
];
