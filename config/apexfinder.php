<?php

return [
    // Filesystem disk (a "local" driver disk) and the folder on it that holds the resource folders. '' = the disk root.
    // Default: the "public" disk = storage/app/public, served at /storage after `php artisan storage:link`,
    // which is exactly where CKFinder kept its "images" and "files" folders, so existing content shows up unchanged.
    'disk' => env('APEXFINDER_DISK', 'public'),
    'root' => env('APEXFINDER_ROOT', ''),

    // Resource folders: each one is a section in the UI with its own folder, types and size limit.
    // "types": extension => MIME types the sniffed content must match. Images are re-encoded on upload; videos and files are stored as-is.
    // php, phtml, phar, htaccess, html, js, svg and friends are blocked even if listed here.
    'resources' => [
        'images' => [
            // Shared with the ApexSEO connector (config apexseo.media.path), so both use one folder.
            'folder' => env('APEXSEO_MEDIA_PATH', 'images'),
            'max_kb' => 10240,
            'types' => [
                'jpg' => ['image/jpeg'],
                'jpeg' => ['image/jpeg'],
                'png' => ['image/png'],
                'gif' => ['image/gif'],
                'webp' => ['image/webp'],
            ],
        ],
        'videos' => [
            'folder' => env('APEXFINDER_VIDEOS_PATH', 'videos'),
            'max_kb' => 204800, // 200 MB; the UI uploads in chunks, so php.ini limits only cap one chunk
            'types' => [
                'mp4' => ['video/mp4', 'video/quicktime', 'video/x-m4v'],
                'webm' => ['video/webm'],
                'mov' => ['video/quicktime'],
            ],
        ],
        'files' => [
            'folder' => env('APEXFINDER_FILES_PATH', 'files'),
            'max_kb' => 20480,
            'types' => [
                'pdf' => ['application/pdf'],
                'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
                'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
                'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
                'zip' => ['application/zip'],
            ],
        ],
    ],

    // Routes: the page lives at /{prefix}, the JSON API under /{prefix}/api. "middleware" is where the site plugs in its own
    // auth and permission checks, e.g. ['web', 'auth:admin'] or the admin panel's middleware classes. "name" prefixes every
    // route name (ApexFinder::routeNames() lists them for permission maps keyed by route name).
    'route' => [
        'prefix' => env('APEXFINDER_PREFIX', 'apexfinder'),
        'middleware' => ['web', 'auth'],
        'name' => 'apexfinder.',
    ],

    // Authorization on top of the middleware: a Gate ability name, checked as Gate::allows($gate, [$action, "$resource/$folder"]),
    // or null to allow every user that passed the middleware. For a closure use ApexFinder::authorizeUsing() in a service provider.
    'gate' => env('APEXFINDER_GATE'),

    // Requests per minute per user (or IP). Reads include thumbnails; writes include uploads (each chunk) and edits.
    'rate_limits' => [
        'read' => 600,
        'write' => 300,
    ],

    // Unfinished chunked uploads wait here (outside the public disk) and are removed after a day.
    'chunk_path' => storage_path('app/apexfinder-chunks'),

    'images' => [
        // Bigger uploads are scaled down to fit (CKFinder's default was 3200 x 2440). null = keep the size.
        'max_width' => 3200,
        'max_height' => 2440,
        'quality' => 85,
        // Store JPEG/PNG uploads as WebP.
        'convert_to_webp' => false,
        // Thumbnail box sizes in px, cached in a hidden ".thumbs" folder inside each resource folder.
        'thumbs' => ['s' => 240, 'm' => 640],
    ],

    // SVG is a script carrier. Opt in only if you trust every uploader: SVGs are then allowed in "images" and rewritten
    // by a strict allow-list sanitiser (no script, foreignObject, event handlers or external references).
    'allow_svg' => false,

    // Where CKEditor / Tiptap quick uploads (upload tab, drag-and-drop, paste) go: a folder inside the target resource
    // ('' = its top). The resource is "images" unless the upload URL says ?type=Files (CKFinder's name) or ?resource=files.
    'quick_upload_folder' => '',

    // Per-folder rules, matched against "{resource}/{folder}" (Str::is patterns, first match wins; the top is "images/").
    // "deny": actions refused there (upload, create_folder, rename, move, copy, delete, edit).
    // "types": extensions allowed for uploads there (a subset of the resource's types).
    'rules' => [
        // 'images/banners*' => ['deny' => ['delete', 'rename', 'move']],
    ],

    // Interface language: vi or en.
    'locale' => 'vi',
];
