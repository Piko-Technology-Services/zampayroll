<?php

/*
| Partner hub: public training library and events, managed by ZamPayroll admins.
|
| Video uploads: PHP must also allow files this big. In php.ini set
| upload_max_filesize and post_max_size above max_video_mb (XAMPP: restart
| Apache after changing it).
*/
return [
    // Where uploaded videos, documents and captions are kept (private; served through the app).
    'disk' => env('HUB_DISK', 'local'),

    'max_video_mb' => (int) env('HUB_MAX_VIDEO_MB', 2048),
    'max_file_mb'  => (int) env('HUB_MAX_FILE_MB', 50),

    // Event times are entered and shown in this time zone (stored in UTC).
    'timezone' => env('HUB_TIMEZONE', 'Africa/Lusaka'),

    // Caption languages offered in the admin form (code => name).
    'caption_languages' => [
        'en'  => 'English',
        'bem' => 'Bemba',
        'nya' => 'Nyanja',
        'ton' => 'Tonga',
        'loz' => 'Lozi',
        'fr'  => 'French',
        'pt'  => 'Portuguese',
    ],

    'event_types' => [
        'online_training' => 'Online training',
        'in_person'       => 'In person',
        'webinar'         => 'Webinar',
        'workshop'        => 'Workshop',
    ],

    // WhatsApp messages: switched on once the WhatsApp Business API is connected.
    'whatsapp' => [
        'enabled' => (bool) env('HUB_WHATSAPP_ENABLED', false),
    ],
];
