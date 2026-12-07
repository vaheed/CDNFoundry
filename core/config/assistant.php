<?php

return [
    'documentation_path' => env('ASSISTANT_DOCUMENTATION_PATH', base_path('../docs')),
    'documentation_version' => env('ASSISTANT_DOCUMENTATION_VERSION'),
    // The assistant settings decide who sees the assistant. The browser and PHP test stacks keep it out of the menu
    // unless a test turns it on.
    'panel_conversations' => env('CDNF_BROWSER_ASSISTANT', env('APP_ENV') !== 'testing') === true,
];
