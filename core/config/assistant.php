<?php

return [
    'documentation_path' => env('ASSISTANT_DOCUMENTATION_PATH', base_path('../docs')),
    'documentation_version' => env('ASSISTANT_DOCUMENTATION_VERSION'),
    // Keep deployment access closed until scope and data protection qualification is complete.
    'panel_conversations' => in_array(env('APP_ENV'), ['local', 'testing'], true) && env('CDNF_BROWSER_ASSISTANT', false) === true,
];
