<?php

namespace Treconyl\ApexFinder\Console;

use Illuminate\Console\Command;
use Treconyl\ApexFinder\Support\Library;

/** Checks the server for what ApexFinder needs; exits 1 when something must be fixed. */
class DoctorCommand extends Command
{
    protected $signature = 'apexfinder:doctor';

    protected $description = 'Check storage link, write permissions, PHP extensions and upload limits for ApexFinder';

    public function handle(): int
    {
        $rows = [];
        $fail = false;
        $add = function (string $check, bool $ok, string $detail, bool $warnOnly = false) use (&$rows, &$fail) {
            $fail = $fail || (! $ok && ! $warnOnly);
            $rows[] = [$check, $ok ? 'OK' : ($warnOnly ? 'WARN' : 'FAIL'), $detail];
        };

        $disk = (string) config('apexfinder.disk');
        if ($disk === 'public') {
            $link = public_path('storage');
            $add('public/storage link', file_exists($link), file_exists($link) ? $link : 'Run: php artisan storage:link');
        }
        foreach (array_keys((array) config('apexfinder.resources', [])) as $key) {
            try {
                $lib = new Library((string) $key);
                $base = $lib->base();
                $add("{$key} folder writable", is_writable($base), $base);
            } catch (\Throwable $e) {
                $add("{$key} folder writable", false, $e->getMessage());
            }
        }
        $chunks = (string) config('apexfinder.chunk_path');
        @mkdir($chunks, 0700, true);
        $add('chunk folder writable', is_writable($chunks), $chunks);

        $add('GD extension', extension_loaded('gd'), extension_loaded('gd') ? 'WebP: '.(function_exists('imagewebp') ? 'yes' : 'no') : 'Enable extension=gd in php.ini');
        $add('fileinfo extension', extension_loaded('fileinfo'), extension_loaded('fileinfo') ? 'ok' : 'Enable extension=fileinfo in php.ini');
        $add('exif extension (photo rotation)', function_exists('exif_read_data'), 'optional', true);

        $upload = Library::iniBytes((string) ini_get('upload_max_filesize'));
        $post = Library::iniBytes((string) ini_get('post_max_size'));
        $images = (new Library('images'))->maxBytes();
        // Below the image limit only warns (big photos fail); below 2 MB fails (most phone photos fail).
        $add('upload_max_filesize', $upload >= $images, ini_get('upload_max_filesize').' (images allow '.round($images / 1048576, 1).' MB; set at least that, 16M recommended)', $upload >= 2 * 1048576);
        $add('post_max_size', $post > $upload || $post === 0, ini_get('post_max_size').' (must be larger than upload_max_filesize)');
        $add('upload chunk size', true, round(Library::chunkBytes() / 1048576, 2).' MB (videos and big files upload in chunks of this size)');

        $this->table(['Check', 'Status', 'Detail'], $rows);

        return $fail ? self::FAILURE : self::SUCCESS;
    }
}
