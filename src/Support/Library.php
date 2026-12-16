<?php

namespace Treconyl\ApexFinder\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Treconyl\ApexFinder\ApexFinder;

/**
 * The library root on disk and every path rule. Callers pass paths relative to the root ("a/b/c.jpg");
 * everything that touches the disk goes through real()/target(), which realpath-confine to the root.
 */
final class Library
{
    // Never stored, listed, renamed to or served, whatever the config says: server-executable or script-carrying types.
    public const BLOCKED = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'pgif', 'inc',
        'htaccess', 'htpasswd', 'ini', 'shtml', 'shtm', 'stm', 'html', 'htm', 'xhtml', 'xht', 'xml', 'svgz',
        'js', 'mjs', 'cjs', 'jsp', 'jspx', 'asp', 'aspx', 'ascx', 'ashx', 'asmx', 'cer', 'cgi', 'pl', 'py', 'rb', 'sh',
        'exe', 'dll', 'bat', 'cmd', 'com', 'ps1', 'vbs', 'hta', 'jar', 'swf', 'msi',
    ];

    public const IMAGES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    // Hidden thumbnail cache inside each resource folder; dot folders are never listed or addressable through the API.
    public const CACHE = '.thumbs';

    private ?string $base = null;

    /** @param string $resource key of config apexfinder.resources (images, videos, files...) */
    public function __construct(public readonly string $resource)
    {
        abort_unless(is_array(config('apexfinder.resources.'.$resource)) && $this->folder() !== '', 404, ApexFinder::t('bad_resource'));
    }

    /** Library for the request's "resource" (default: images). Keys are config keys, never paths. */
    public static function fromRequest(\Illuminate\Http\Request $request): self
    {
        $key = $request->input('resource', 'images');

        return new self(is_string($key) && preg_match('/^[a-z0-9_-]{1,40}$/', $key) ? $key : '-');
    }

    /** Rule/authorization scope of a folder: "{resource}/{folder}". */
    public function scope(string $folder): string
    {
        return $this->resource.'/'.$folder;
    }

    private function folder(): string
    {
        return trim((string) config('apexfinder.resources.'.$this->resource.'.folder'), '/\\');
    }

    public function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk((string) config('apexfinder.disk', 'public'));
    }

    /** The resource folder relative to the disk root, e.g. "images". */
    public function root(): string
    {
        return trim(trim((string) config('apexfinder.root', ''), '/\\').'/'.$this->folder(), '/');
    }

    /** Real path of the root, created on first use. */
    public function base(): string
    {
        if ($this->base === null) {
            $disk = $this->disk();
            $disk->makeDirectory($this->root());
            $real = realpath($disk->path($this->root()));
            abort_unless($real !== false && is_dir($real), 500, ApexFinder::t('root_missing'));
            $this->base = $real;
        }

        return $this->base;
    }

    public function inside(string $real): bool
    {
        $base = $this->base();

        return $real === $base || str_starts_with($real, rtrim($base, '/\\').DIRECTORY_SEPARATOR);
    }

    /** Normalise a caller-supplied relative path; reject anything that could leave the root or hide a file. */
    public function clean(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        // Reject arrays, over-long paths, control chars/NUL, backslashes, drive letters (':'), URL-breaking chars,
        // absolute paths, dot segments ('..', '.git', '.apexfinder') and dot/space-only segments.
        $bad = ! is_string($raw) || strlen($raw) > 1024 || preg_match('#[\x00-\x1f\\\\:%?\#*<>|"]#', $raw) || str_starts_with($raw, '/');
        $segments = is_string($raw) ? explode('/', $raw) : [];
        foreach ($segments as $s) {
            if ($s !== '' && $s !== '.' && (str_starts_with($s, '.') || trim($s, " .\t") === '' || $s === '_thumbs')) {
                $bad = true;
            }
        }
        abort_if($bad, 422, ApexFinder::t('bad_path'));

        return implode('/', array_filter($segments, fn ($s) => $s !== '' && $s !== '.'));
    }

    /** Real path of an existing entry inside the root. $type: 'dir', 'file' or null for either. */
    public function real(mixed $raw, ?string $type = null): string
    {
        $rel = $this->clean($raw);
        $real = realpath($this->base().($rel === '' ? '' : DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel)));
        abort_if($real === false, 404, ApexFinder::t('not_found'));
        abort_unless($this->inside($real), 422, ApexFinder::t('outside'));
        abort_if($type === 'dir' && ! is_dir($real), 422, ApexFinder::t('not_folder'));
        abort_if($type === 'file' && ! is_file($real), 422, ApexFinder::t('not_file'));
        abort_if(is_file($real) && $this->blocked($real), 422, ApexFinder::t('blocked_type'));

        return $real;
    }

    /** Path relative to the root, with forward slashes. */
    public function rel(string $real): string
    {
        return ltrim(str_replace('\\', '/', substr($real, strlen($this->base()))), '/');
    }

    public function blocked(string $name): bool
    {
        $ext = Str::lower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($ext, self::BLOCKED, true) || ($ext === 'svg' && ! config('apexfinder.allow_svg'));
    }

    /** Public URL of a file, each segment URL-encoded (old CKFinder names may hold spaces or Vietnamese). */
    public function url(string $rel): string
    {
        $path = trim($this->root().'/'.$rel, '/');
        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));

        return $this->disk()->url($encoded);
    }

    /** Folder name as a URL-friendly slug ("Sản phẩm mới" -> "san-pham-moi"). */
    public function folderName(mixed $raw): string
    {
        $name = Str::limit(Str::slug(is_string($raw) ? $raw : ''), 100, '');
        abort_if($name === '', 422, ApexFinder::t('bad_name'));

        return $name;
    }

    /** File name as slug + lower-case extension. Inner dots become dashes, so "shell.php.jpg" -> "shell-php.jpg". */
    public function fileName(mixed $raw, string $ext): string
    {
        $raw = is_string($raw) ? $raw : '';
        // The caller may type an extension or not; it is always replaced by the one we trust ("v1.2 final" keeps its dot part).
        $base = preg_match('/^[A-Za-z0-9]{1,5}$/', pathinfo($raw, PATHINFO_EXTENSION)) ? pathinfo($raw, PATHINFO_FILENAME) : $raw;
        $slug = Str::limit(Str::slug(str_replace('.', ' ', $base)), 120, '');
        abort_if($slug === '', 422, ApexFinder::t('bad_name'));

        return $slug.'.'.$ext;
    }

    /** $name in $dir, or name-1, name-2, ... if taken. */
    public function unique(string $dir, string $name): string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $ext === '' ? $name : substr($name, 0, -strlen($ext) - 1);
        $candidate = $name;
        for ($i = 1; file_exists($dir.DIRECTORY_SEPARATOR.$candidate); $i++) {
            $candidate = $stem.'-'.$i.($ext === '' ? '' : '.'.$ext);
        }

        return $candidate;
    }

    /** Child entries of a real folder that the library shows: no dot entries, CKFinder thumbs, blocked types or escaping links. */
    public function children(string $dir): array
    {
        $out = [];
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $f) {
            $name = $f->getFilename();
            $real = $f->getRealPath();
            if (! $real || $name[0] === '.' || $name === '_thumbs' || ! $this->inside($real) || (! is_dir($real) && $this->blocked($name))) {
                continue;
            }
            $out[] = $f;
        }

        return $out;
    }

    /** True for symlinks and Windows junctions: the resolved path is not the path itself. */
    public function isLink(\SplFileInfo $f, string $parentReal): bool
    {
        return $f->isLink() || $f->getRealPath() !== $parentReal.DIRECTORY_SEPARATOR.$f->getFilename();
    }

    /** Copy a folder tree without following links (a link could pull outside files into the public root). */
    public function copyTree(string $from, string $to): void
    {
        abort_unless(@mkdir($to, 0755) || is_dir($to), 500, ApexFinder::t('write_failed'));
        foreach (new \FilesystemIterator($from, \FilesystemIterator::SKIP_DOTS) as $f) {
            $name = $f->getFilename();
            if ($this->isLink($f, $from) || $name[0] === '.' || (! $f->isDir() && $this->blocked($name))) {
                continue;
            }
            $target = $to.DIRECTORY_SEPARATOR.$name;
            $f->isDir() ? $this->copyTree($f->getPathname(), $target) : copy($f->getPathname(), $target);
        }
    }

    /** Delete a folder tree; links are removed themselves, never followed (so a link to outside data cannot wipe it). */
    public function deleteTree(string $dir): bool
    {
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $f) {
            $path = $f->getPathname();
            $ok = $this->isLink($f, $dir) ? (@unlink($path) || @rmdir($path)) : ($f->isDir() ? $this->deleteTree($path) : @unlink($path));
            if (! $ok) {
                return false;
            }
        }

        return @rmdir($dir);
    }

    /** Upload types allowed in a folder: resource types minus blocked, narrowed by the folder rule, plus svg on opt-in. */
    public function types(string $folder): array
    {
        $types = (array) config('apexfinder.resources.'.$this->resource.'.types', []);
        if (config('apexfinder.allow_svg') && $this->resource === 'images') {
            $types['svg'] = ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'];
        }
        $types = array_diff_key($types, array_flip(array_diff(self::BLOCKED, ['svg'])));
        $only = ApexFinder::rule($this->scope($folder))['types'] ?? null;

        return is_array($only) ? array_intersect_key($types, array_flip($only)) : $types;
    }

    /** Largest file of this resource, in bytes (chunked uploads can exceed the php.ini limits). */
    public function maxBytes(): int
    {
        return max(1, (int) config('apexfinder.resources.'.$this->resource.'.max_kb', 10240)) * 1024;
    }

    /** Largest single-request upload: the resource limit capped by upload_max_filesize and post_max_size. */
    public function requestBytes(): int
    {
        return min($this->maxBytes(), self::phpLimit());
    }

    /** Chunk size the UI must use: 8 MB, or less when php.ini allows less (64 KB kept for the form fields). */
    public static function chunkBytes(): int
    {
        return max(256 * 1024, min(8 * 1024 * 1024, self::phpLimit() - 64 * 1024));
    }

    public static function phpLimit(): int
    {
        $limits = [PHP_INT_MAX];
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $bytes = self::iniBytes((string) ini_get($key));
            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }

        return min($limits);
    }

    public static function iniBytes(string $v): int
    {
        $n = (int) $v;

        return match (Str::lower(substr(trim($v), -1))) {
            'g' => $n * 1024 ** 3, 'm' => $n * 1024 ** 2, 'k' => $n * 1024, default => $n,
        };
    }
}
