<?php

// The checkout's "How did you hear about us?" field (<x-lavidya::heard />). Override in lang/vendor/lavidya/en/heard.php.
return [
    'label' => 'How did you hear about us?',
    'optional' => 'Optional',
    'none' => 'Prefer not to say',
    'sources' => [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'tiktok' => 'TikTok',
        'youtube' => 'YouTube',
        'google' => 'Google search',
        'ai' => 'ChatGPT, Gemini or another AI assistant',
        'friend' => 'A friend or family member',
        'other' => 'Other',
    ],
];
