<?php

namespace Treconyl\ApexFinder\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Treconyl\ApexFinder\ApexFinder;
use Treconyl\ApexFinder\Support\Images;
use Treconyl\ApexFinder\Support\Library;
use Treconyl\ApexFinder\Support\SvgSanitizer;

class FinderController extends Controller
{
    private const BULK_MAX = 200;

    private const SEARCH_MAX = 500;

    // Set at the start of every action: the controller instance is reused across requests.
    private Library $lib;

    /** The file manager page; ?picker=1 or CKEditor's ?CKEditorFuncNum=N turn on picker mode. */
    public function page(Request $request)
    {
        $funcNum = $request->query('CKEditorFuncNum');
        $resources = [];
        foreach (array_keys((array) config('apexfinder.resources', [])) as $key) {
            $lib = new Library((string) $key);
            if (ApexFinder::allows($request, 'view', $lib->scope(''))) {
                $resources[] = ['key' => $key, 'maxBytes' => $lib->maxBytes(), 'types' => array_keys($lib->types(''))];
            }
        }
        abort_if($resources === [], 403, ApexFinder::t('forbidden'));
        // CKEditor 4 passes type=Images / Files (CKFinder's resource names); ?resource= picks one directly.
        $start = Str::lower((string) ($request->query('resource') ?? $request->query('type') ?? ''));
        $config = [
            'api' => url(config('apexfinder.route.prefix', 'apexfinder').'/api'),
            'csrf' => csrf_token(),
            'locale' => ApexFinder::locale(),
            'resources' => $resources,
            'resource' => in_array($start, array_column($resources, 'key'), true) ? $start : $resources[0]['key'],
            'picker' => $request->boolean('picker') || $funcNum !== null,
            'multiple' => $request->boolean('multiple'),
            'ckFuncNum' => is_string($funcNum) && ctype_digit($funcNum) ? (int) $funcNum : null,
            'chunkBytes' => Library::chunkBytes(),
        ];
        $asset = fn (string $file) => asset('vendor/apexfinder/'.$file).'?v='.@filemtime(public_path('vendor/apexfinder/'.$file));

        return response()->view('apexfinder::browser', ['config' => $config, 'asset' => $asset])
            ->header('X-Frame-Options', 'SAMEORIGIN');
    }

    /** Folders and files of one folder (or, with q, a recursive search below it), sorted and paged. */
    public function list(Request $request): array
    {
        $this->lib = Library::fromRequest($request);
        $folder = $this->lib->clean($request->query('folder'));
        $dir = $this->lib->real($folder, 'dir');
        $this->check($request, 'view', $folder);

        $q = Str::lower(trim((string) (is_scalar($request->query('q')) ? $request->query('q') : '')));
        $entries = $q === '' ? $this->lib->children($dir) : $this->search($dir, $q);
        $folders = [];
        $files = [];
        $onlyImages = $request->boolean('images');
        foreach ($entries as $f) {
            if ($f->isDir()) {
                $folders[] = $f;
            } elseif (! $onlyImages || isset(Library::IMAGES[Str::lower($f->getExtension())])) {
                $files[] = $f;
            }
        }

        $sort = in_array($request->query('sort'), ['name', 'date', 'size'], true) ? $request->query('sort') : 'name';
        $desc = $request->query('order') === 'desc';
        $key = fn (\SplFileInfo $f) => match ($sort) {
            'date' => $f->getMTime(), 'size' => $f->isDir() ? 0 : $f->getSize(), default => Str::lower($f->getFilename()),
        };
        $cmp = fn ($a, $b) => ($desc ? -1 : 1) * ($key($a) <=> $key($b) ?: strnatcasecmp($a->getFilename(), $b->getFilename()));
        usort($folders, $cmp);
        usort($files, $cmp);

        $perPage = max(1, min(200, (int) $request->query('per_page', 100)));
        $total = count($files);
        $last = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($last, (int) $request->query('page', 1)));

        return [
            'folder' => $folder,
            'folders' => array_map(fn ($f) => $this->folderDto($f->getRealPath()), $folders),
            'files' => array_map(fn ($f) => $this->fileDto($f->getRealPath()), array_slice($files, ($page - 1) * $perPage, $perPage)),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $last, 'truncated' => $q !== '' && count($entries) >= self::SEARCH_MAX],
            'can' => ApexFinder::permissions($request, $this->lib->scope($folder)),
            'types' => array_keys($this->lib->types($folder)),
        ];
    }

    /** Subfolders only, for the lazy tree. */
    public function folders(Request $request): array
    {
        $this->lib = Library::fromRequest($request);
        $folder = $this->lib->clean($request->query('folder'));
        $dir = $this->lib->real($folder, 'dir');
        $this->check($request, 'view', $folder);
        $out = [];
        foreach ($this->lib->children($dir) as $f) {
            if ($f->isDir()) {
                $out[] = $this->folderDto($f->getRealPath());
            }
        }
        usort($out, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        return ['folder' => $folder, 'folders' => $out];
    }

    public function info(Request $request): array
    {
        $this->lib = Library::fromRequest($request);
        $real = $this->lib->real($request->query('path'));
        $this->check($request, 'view', $this->parentRel($real));

        return is_dir($real) ? $this->folderDto($real) : $this->fileDto($real, true);
    }

    public function createFolder(Request $request): JsonResponse
    {
        $this->lib = Library::fromRequest($request);
        $parent = $this->lib->clean($request->input('folder'));
        $dir = $this->lib->real($parent, 'dir');
        $this->check($request, 'create_folder', $parent);
        $name = $this->lib->folderName($request->input('name'));
        abort_if(file_exists($dir.DIRECTORY_SEPARATOR.$name), 422, ApexFinder::t('exists'));
        abort_unless(@mkdir($dir.DIRECTORY_SEPARATOR.$name, 0755), 500, ApexFinder::t('write_failed'));

        return response()->json($this->folderDto($dir.DIRECTORY_SEPARATOR.$name), 201);
    }

    /** Upload one or many files (field "file" or "files[]") into a folder. Each file succeeds or fails on its own. */
    public function upload(Request $request): JsonResponse
    {
        $this->lib = Library::fromRequest($request);
        $folder = $this->lib->clean($request->input('folder'));
        $dir = $this->lib->real($folder, 'dir');
        $this->check($request, 'upload', $folder);

        $files = array_merge(array_filter([$request->file('file')]), array_values(array_filter((array) $request->file('files'))));
        abort_if($files === [], 422, ApexFinder::t('no_file'));
        abort_if(count($files) > 50, 422, ApexFinder::t('too_many'));
        $saved = [];
        $errors = [];
        foreach ($files as $file) {
            $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : '?';
            try {
                abort_unless($file instanceof UploadedFile, 422, ApexFinder::t('no_file'));
                $saved[] = $this->fileDto($this->storeUpload($file, $dir, $folder));
            } catch (HttpException $e) {
                $errors[] = ['name' => $name, 'message' => $e->getMessage()];
            }
        }

        return response()->json(['files' => $saved, 'errors' => $errors], $saved === [] ? 422 : 201);
    }

    /**
     * Chunked upload for files bigger than one request may carry (videos): chunks arrive in order, are appended to a
     * part file outside the public disk, and the last chunk runs the same checks as a normal upload on the whole file.
     */
    public function chunk(Request $request): JsonResponse
    {
        $this->lib = Library::fromRequest($request);
        $folder = $this->lib->clean($request->input('folder'));
        $dir = $this->lib->real($folder, 'dir');
        $this->check($request, 'upload', $folder);
        $id = $request->input('upload_id');
        $index = filter_var($request->input('index'), FILTER_VALIDATE_INT);
        $total = filter_var($request->input('total'), FILTER_VALIDATE_INT);
        $size = filter_var($request->input('size'), FILTER_VALIDATE_INT);
        $chunk = $request->file('chunk');
        abort_unless(is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id) && $index !== false && $total !== false && $size !== false
            && $index >= 0 && $total >= 1 && $total <= 100000 && $index < $total && $size > 0, 422, ApexFinder::t('bad_chunk'));
        abort_unless($chunk instanceof UploadedFile && $chunk->isValid() && $chunk->getSize() <= Library::chunkBytes(), 422, ApexFinder::t('bad_chunk'));

        $store = (string) config('apexfinder.chunk_path', storage_path('app/apexfinder-chunks'));
        File::ensureDirectoryExists($store, 0700);
        $part = $store.DIRECTORY_SEPARATOR.$id.'.part';
        $metaFile = $store.DIRECTORY_SEPARATOR.$id.'.json';
        $owner = $this->lib->scope($folder).'|'.($request->user()?->getAuthIdentifier() ?? $request->ip());

        if ($index === 0) {
            $this->sweepChunks($store);
            $name = (string) $request->input('name');
            $ext = Str::lower(pathinfo($name, PATHINFO_EXTENSION));
            $types = $this->lib->types($folder);
            abort_if($ext === '' || $this->lib->blocked('x.'.$ext) || ! isset($types[$ext]), 422, ApexFinder::t('type_not_allowed', ['ext' => $ext ?: '?']));
            $max = $this->lib->maxBytes();
            abort_if($size > $max, 422, ApexFinder::t('too_big', ['max' => round($max / 1048576, 1).' MB']));
            // Sniff the first chunk early so a fake video is refused before 200 MB are sent; the whole file is checked again at the end.
            $mime = @(new \finfo(FILEINFO_MIME_TYPE))->file((string) $chunk->getRealPath());
            abort_unless(is_string($mime) && in_array($mime, $types[$ext], true), 422, ApexFinder::t('content_mismatch', ['ext' => $ext]));
            $meta = ['owner' => $owner, 'name' => $name, 'size' => $size, 'total' => $total, 'next' => 0];
            @unlink($part);
        } else {
            $meta = is_file($metaFile) ? json_decode((string) file_get_contents($metaFile), true) : null;
            abort_unless(is_array($meta) && $meta['owner'] === $owner && $meta['size'] === $size && $meta['total'] === $total, 422, ApexFinder::t('bad_chunk'));
        }
        abort_unless($meta['next'] === $index, 409, ApexFinder::t('bad_chunk'));

        $in = fopen((string) $chunk->getRealPath(), 'rb');
        $out = fopen($part, 'ab');
        $ok = $in && $out && stream_copy_to_stream($in, $out) !== false;
        $in && fclose($in);
        $out && fclose($out);
        clearstatcache(true, $part);
        if (! $ok || filesize($part) > $size) {
            @unlink($part);
            @unlink($metaFile);
            abort(422, ApexFinder::t('bad_chunk'));
        }

        if ($index < $total - 1) {
            $meta['next'] = $index + 1;
            file_put_contents($metaFile, json_encode($meta));

            return response()->json(['received' => $index + 1]);
        }
        @unlink($metaFile);
        try {
            abort_unless(filesize($part) === $size, 422, ApexFinder::t('bad_chunk'));

            return response()->json($this->fileDto($this->store($part, $meta['name'], $size, $dir, $folder)), 201);
        } finally {
            @unlink($part);
        }
    }

    /** Drop part files of uploads abandoned more than a day ago. */
    private function sweepChunks(string $store): void
    {
        foreach (glob($store.DIRECTORY_SEPARATOR.'*.{part,json}', GLOB_BRACE) ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }

    /**
     * Editor quick uploads, field "upload": CKEditor 4 upload tab (legacy form post, answered with a callFunction script when
     * CKEditorFuncNum is present), CKEditor 4 paste/drag-drop and CKEditor 5 / Tiptap (JSON {uploaded, fileName, url}).
     * ?type=Images|Files (CKFinder names) or ?resource= picks the resource; default images.
     */
    public function quickUpload(Request $request): Response
    {
        $funcNum = $request->query('CKEditorFuncNum');
        $legacy = is_string($funcNum) && ctype_digit($funcNum) && $request->query('responseType') !== 'json';
        try {
            abort_unless($this->quickUploadToken($request), 419, ApexFinder::t('csrf'));
            $key = Str::lower((string) ($request->query('resource') ?? $request->query('type') ?? 'images'));
            $this->lib = new Library(is_array(config('apexfinder.resources.'.$key)) ? $key : 'images');
            $folder = $this->lib->clean(config('apexfinder.quick_upload_folder', ''));
            $dir = $this->ensureFolder($folder);
            $this->check($request, 'upload', $folder);
            $file = $request->file('upload');
            abort_unless($file instanceof UploadedFile, 422, ApexFinder::t('no_file'));
            $real = $this->storeUpload($file, $dir, $folder, imagesOnly: $this->lib->resource === 'images');
            $url = $this->lib->url($this->lib->rel($real));
            $result = ['uploaded' => 1, 'fileName' => basename($real), 'url' => $url];
            $status = 200;
        } catch (HttpException $e) {
            // CKEditor 4 replaces the message of any non-2xx answer with "HTTP error (422)": validation errors go out as 200.
            [$url, $result, $status] = ['', ['uploaded' => 0, 'error' => ['message' => $e->getMessage()]], $e->getStatusCode() === 422 ? 200 : $e->getStatusCode()];
        }
        if (! $legacy) {
            return response()->json($result, $status);
        }
        // The legacy form posts into a hidden iframe; this script hands the URL (or the error) back to the dialog.
        $args = implode(', ', array_map(fn ($v) => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE),
            [(int) $funcNum, $url, $result['error']['message'] ?? '']));

        return response('<!DOCTYPE html><script>window.parent.CKEDITOR.tools.callFunction('.$args.');</script>', 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * Laravel's CSRF token (header or _token field), or CKEditor 4's double-submit token: the "ckCsrfToken" field must equal
     * the "ckCsrfToken" cookie. The cookie is read from the raw header because EncryptCookies drops cookies it did not set.
     */
    private function quickUploadToken(Request $request): bool
    {
        if (app()->runningUnitTests()) {
            return true; // same rule as Laravel's own CSRF middleware
        }
        $session = $request->hasSession() ? $request->session()->token() : null;
        $sent = $request->header('X-CSRF-TOKEN') ?? $request->input('_token');
        if (is_string($session) && is_string($sent) && hash_equals($session, $sent)) {
            return true;
        }
        $field = $request->input('ckCsrfToken');
        preg_match('/(?:^|;\s*)ckCsrfToken=([A-Za-z0-9]+)/', (string) $request->header('Cookie'), $m);

        return is_string($field) && strlen($field) >= 32 && isset($m[1]) && hash_equals($m[1], $field);
    }

    public function rename(Request $request): array
    {
        $this->lib = Library::fromRequest($request);
        $real = $this->lib->real($request->input('path'));
        abort_if($real === $this->lib->base(), 422, ApexFinder::t('root_locked'));
        $this->checkEntry($request, 'rename', $real);
        $dir = dirname($real);
        // A file keeps its extension: renaming can never turn an image into an executable type.
        $name = is_dir($real)
            ? $this->lib->folderName($request->input('name'))
            : $this->lib->fileName($request->input('name'), Str::lower(pathinfo($real, PATHINFO_EXTENSION)));
        if ($name !== basename($real)) {
            // The exact-name scan matters on case-sensitive disks: "Logo.jpg" -> "logo.jpg" must not replace another "logo.jpg".
            $taken = in_array($name, scandir($dir) ?: [], true) || (file_exists($dir.DIRECTORY_SEPARATOR.$name) && strcasecmp($name, basename($real)) !== 0);
            abort_if($taken, 422, ApexFinder::t('exists'));
            abort_unless(@rename($real, $dir.DIRECTORY_SEPARATOR.$name), 500, ApexFinder::t('write_failed'));
        }
        $new = $dir.DIRECTORY_SEPARATOR.$name;

        return is_dir($new) ? $this->folderDto($new) : $this->fileDto($new);
    }

    public function move(Request $request): array
    {
        return $this->transfer($request, 'move');
    }

    public function copy(Request $request): array
    {
        return $this->transfer($request, 'copy');
    }

    public function delete(Request $request): array
    {
        $this->lib = Library::fromRequest($request);
        $deleted = [];
        foreach ($this->paths($request) as $real) {
            abort_if($real === $this->lib->base(), 422, ApexFinder::t('root_locked'));
            $this->checkEntry($request, 'delete', $real);
            $rel = $this->lib->rel($real);
            $ok = is_dir($real) ? $this->lib->deleteTree($real) : @unlink($real);
            abort_unless($ok, 500, ApexFinder::t('write_failed'));
            $deleted[] = $rel;
        }

        return ['deleted' => $deleted];
    }

    /** Rotate, crop, resize (in that order: crop coordinates are in the rotated image). Saves as a new file unless overwrite. */
    public function edit(Request $request): JsonResponse
    {
        $this->lib = Library::fromRequest($request);
        $real = $this->lib->real($request->input('path'), 'file');
        $folder = $this->parentRel($real);
        $this->check($request, 'edit', $folder);
        $ext = Str::lower(pathinfo($real, PATHINFO_EXTENSION));
        abort_unless(isset(Library::IMAGES[$ext]), 422, ApexFinder::t('not_image'));
        $v = $request->validate([
            'rotate' => ['nullable', 'integer', 'in:0,90,180,270,-90'],
            'crop' => ['nullable', 'array'],
            'crop.x' => ['required_with:crop', 'integer', 'min:0'],
            'crop.y' => ['required_with:crop', 'integer', 'min:0'],
            'crop.width' => ['required_with:crop', 'integer', 'min:1'],
            'crop.height' => ['required_with:crop', 'integer', 'min:1'],
            'width' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'height' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'overwrite' => ['nullable', 'boolean'],
            'name' => ['nullable', 'string', 'max:200'],
        ]);
        abort_if(($v['width'] ?? 0) * ($v['height'] ?? 0) > Images::MAX_PIXELS, 422, ApexFinder::t('too_many_pixels'));

        $img = Images::load($real);
        if ($rotate = (int) ($v['rotate'] ?? 0)) {
            $img = Images::rotate($img, -$rotate); // UI degrees are clockwise, GD's are counter-clockwise
        }
        if (isset($v['crop'])) {
            $c = $v['crop'];
            $img = Images::crop($img, $c['x'], $c['y'], $c['width'], $c['height']);
        }
        if (isset($v['width']) || isset($v['height'])) {
            $w = imagesx($img);
            $h = imagesy($img);
            $img = Images::resize($img, $v['width'] ?? max(1, (int) round($w * $v['height'] / $h)), $v['height'] ?? max(1, (int) round($h * $v['width'] / $w)));
        }

        $dir = dirname($real);
        if (! empty($v['overwrite'])) {
            $target = $real;
        } else {
            abort_unless(ApexFinder::allows($request, 'upload', $this->lib->scope($folder)), 403, ApexFinder::t('forbidden'));
            $name = $this->lib->fileName($v['name'] ?? pathinfo($real, PATHINFO_FILENAME).'-edited', $ext);
            $target = $dir.DIRECTORY_SEPARATOR.$this->lib->unique($dir, $name);
        }
        Images::save($img, $ext, $target);
        clearstatcache(true, $target);

        return response()->json($this->fileDto($target, true), $target === $real ? 200 : 201);
    }

    /** Thumbnail generated on first request, cached under {resource folder}/.thumbs/{size} and rebuilt when the source changes. */
    public function thumb(Request $request): BinaryFileResponse
    {
        $this->lib = Library::fromRequest($request);
        $real = $this->lib->real($request->query('path'), 'file');
        $this->check($request, 'view', $this->parentRel($real));
        $ext = Str::lower(pathinfo($real, PATHINFO_EXTENSION));
        abort_unless(isset(Library::IMAGES[$ext]), 404, ApexFinder::t('not_image'));
        $sizes = (array) config('apexfinder.images.thumbs', ['s' => 240, 'm' => 640]);
        $size = is_string($request->query('size')) && isset($sizes[$request->query('size')]) ? $request->query('size') : array_key_first($sizes);
        $box = max(16, min(2000, (int) $sizes[$size]));

        $out = $ext === 'gif' ? 'png' : $ext;
        $dir = $this->lib->base().DIRECTORY_SEPARATOR.Library::CACHE.DIRECTORY_SEPARATOR.$size;
        $cached = $dir.DIRECTORY_SEPARATOR.sha1($this->lib->rel($real)).'.'.$out;
        if (! is_file($cached) || filemtime($cached) < filemtime($real)) {
            File::ensureDirectoryExists($dir, 0755);
            Images::save(Images::fit(Images::load($real), $box, $box), $out, $cached);
        }

        return response()->file($cached, ['Content-Type' => Library::IMAGES[$out], 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---------------------------------------------------------------------------------------------------------

    /** Validate an UploadedFile, then store it. */
    private function storeUpload(UploadedFile $file, string $dir, string $folder, bool $imagesOnly = false): string
    {
        abort_unless($file->isValid(), 422, ApexFinder::t('upload_failed'));

        return $this->store((string) $file->getRealPath(), $file->getClientOriginalName(), (int) $file->getSize(), $dir, $folder, $imagesOnly, $this->lib->requestBytes());
    }

    /** Check, sniff, re-encode (images) and write one file from a temp path, which it consumes. Returns the stored real path. */
    private function store(string $tmp, string $clientName, int $size, string $dir, string $folder, bool $imagesOnly = false, ?int $max = null): string
    {
        $max ??= $this->lib->maxBytes();
        abort_if($size > $max, 422, ApexFinder::t('too_big', ['max' => round($max / 1048576, 1).' MB']));

        $ext = Str::lower(pathinfo($clientName, PATHINFO_EXTENSION));
        $types = $this->lib->types($folder);
        if ($imagesOnly) {
            $types = array_intersect_key($types, Library::IMAGES);
        }
        abort_if($ext === '' || $this->lib->blocked('x.'.$ext) || ! isset($types[$ext]), 422, ApexFinder::t('type_not_allowed', ['ext' => $ext ?: '?']));

        // Never trust the client MIME: sniff the bytes and require the sniffed type to match the extension.
        $mime = @(new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        abort_unless(is_string($mime) && in_array($mime, $types[$ext], true), 422, ApexFinder::t('content_mismatch', ['ext' => $ext]));

        if (isset(Library::IMAGES[$ext])) {
            $info = @getimagesize($tmp);
            abort_unless($info && $info['mime'] === Library::IMAGES[$ext], 422, ApexFinder::t('not_image'));
            // Re-encoding through GD drops everything but pixels (EXIF, comments, appended payloads).
            // shortcut: animated GIFs keep only their first frame; add a GIF passthrough if the owner needs animation.
            $img = Images::fit(Images::load($tmp), config('apexfinder.images.max_width'), config('apexfinder.images.max_height'));
            $outExt = $ext === 'jpeg' ? 'jpg' : $ext;
            if (config('apexfinder.images.convert_to_webp') && in_array($outExt, ['jpg', 'png'], true) && function_exists('imagewebp')) {
                $outExt = 'webp';
            }
            $target = $dir.DIRECTORY_SEPARATOR.$this->lib->unique($dir, $this->lib->fileName($clientName, $outExt));
            Images::save($img, $outExt, $target);

            return $target;
        }

        $target = $dir.DIRECTORY_SEPARATOR.$this->lib->unique($dir, $this->lib->fileName($clientName, $ext));
        if ($ext === 'svg') {
            $clean = SvgSanitizer::clean((string) file_get_contents($tmp));
            abort_if($clean === null, 422, ApexFinder::t('content_mismatch', ['ext' => $ext]));
            abort_unless(file_put_contents($target, $clean) !== false, 500, ApexFinder::t('write_failed'));
        } else {
            abort_unless(@rename($tmp, $target) || @copy($tmp, $target), 500, ApexFinder::t('write_failed'));
        }

        return $target;
    }

    /** Move or copy many entries into one folder; names that are taken get a -1, -2 suffix. */
    private function transfer(Request $request, string $action): array
    {
        $this->lib = Library::fromRequest($request);
        $to = $this->lib->clean($request->input('to'));
        $dest = $this->lib->real($to, 'dir');
        $this->check($request, $action, $to);
        $done = [];
        foreach ($this->paths($request) as $real) {
            abort_if($real === $this->lib->base(), 422, ApexFinder::t('root_locked'));
            $this->checkEntry($request, $action, $real);
            abort_if($dest === $real || str_starts_with($dest, $real.DIRECTORY_SEPARATOR), 422, ApexFinder::t('into_itself'));
            if ($action === 'move' && dirname($real) === $dest) {
                continue; // already there
            }
            $target = $dest.DIRECTORY_SEPARATOR.$this->lib->unique($dest, basename($real));
            if ($action === 'move') {
                abort_unless(@rename($real, $target), 500, ApexFinder::t('write_failed'));
            } elseif (is_dir($real)) {
                $this->lib->copyTree($real, $target);
            } else {
                abort_unless(@copy($real, $target), 500, ApexFinder::t('write_failed'));
            }
            $done[] = $this->lib->rel($target);
        }

        return [$action === 'move' ? 'moved' : 'copied' => $done];
    }

    /** Resolve the "paths" array of a bulk request; every entry must exist inside the root. */
    private function paths(Request $request): array
    {
        $raw = $request->input('paths');
        abort_unless(is_array($raw) && $raw !== [] && count($raw) <= self::BULK_MAX, 422, ApexFinder::t('bad_selection'));

        return array_values(array_unique(array_map(fn ($p) => $this->lib->real($p), $raw)));
    }

    private function check(Request $request, string $action, string $folder): void
    {
        ApexFinder::authorize($request, $action, $this->lib->scope($folder));
    }

    /** Check $action where an entry lives and, for a folder, on it and every folder below, so a parent cannot carry a protected folder away. */
    private function checkEntry(Request $request, string $action, string $real): void
    {
        $this->check($request, $action, $this->parentRel($real));
        if (is_dir($real)) {
            $this->checkTree($request, $action, $real);
        }
    }

    private function checkTree(Request $request, string $action, string $dir): void
    {
        $this->check($request, $action, $this->lib->rel($dir));
        foreach ($this->lib->children($dir) as $f) {
            if ($f->isDir() && ! $this->lib->isLink($f, $dir)) {
                $this->checkTree($request, $action, $f->getPathname());
            }
        }
    }

    private function parentRel(string $real): string
    {
        return $real === $this->lib->base() ? '' : $this->lib->rel(dirname($real));
    }

    /** Create a configured folder (quick-upload target) one segment at a time, re-checking confinement after each step. */
    private function ensureFolder(string $rel): string
    {
        $cur = $this->lib->base();
        foreach ($rel === '' ? [] : explode('/', $rel) as $seg) {
            if (! file_exists($cur.DIRECTORY_SEPARATOR.$seg)) {
                @mkdir($cur.DIRECTORY_SEPARATOR.$seg, 0755);
            }
            $cur = $this->lib->real(ltrim($this->lib->rel($cur).'/'.$seg, '/'), 'dir');
        }

        return $cur;
    }

    /** Recursive name search below $dir; never follows links out of the root, stops at SEARCH_MAX hits. */
    private function search(string $dir, string $q): array
    {
        $hits = [];
        $stack = [$dir];
        $seen = 0;
        while ($stack && count($hits) < self::SEARCH_MAX && $seen++ < 20000) {
            foreach ($this->lib->children(array_pop($stack)) as $f) {
                if ($f->isDir()) {
                    $stack[] = $f->getRealPath();
                }
                if (str_contains(Str::lower($f->getFilename()), $q) || str_contains(Str::slug($f->getFilename()), Str::slug($q))) {
                    $hits[] = $f;
                }
            }
        }

        return $hits;
    }

    private function folderDto(string $real): array
    {
        $hasChildren = false;
        foreach ($this->lib->children($real) as $c) {
            if ($c->isDir()) {
                $hasChildren = true;
                break;
            }
        }

        return [
            'type' => 'folder',
            'name' => basename($real),
            'path' => $this->lib->rel($real),
            'modified_at' => gmdate('c', (int) filemtime($real)),
            'has_children' => $hasChildren,
        ];
    }

    private function fileDto(string $real, bool $full = false): array
    {
        $rel = $this->lib->rel($real);
        $ext = Str::lower(pathinfo($real, PATHINFO_EXTENSION));
        $isImage = isset(Library::IMAGES[$ext]);
        // getimagesize reads only the header, and only for files on the current page.
        $dim = $isImage ? @getimagesize($real) : false;
        $dto = [
            'type' => 'file',
            'name' => basename($real),
            'path' => $rel,
            'folder' => str_contains($rel, '/') ? dirname($rel) : '',
            'ext' => $ext,
            'url' => $this->lib->url($rel),
            'size' => (int) filesize($real),
            'modified_at' => gmdate('c', (int) filemtime($real)),
            'image' => $isImage,
            'width' => $dim ? $dim[0] : null,
            'height' => $dim ? $dim[1] : null,
            'version' => (int) filemtime($real), // cache-buster for thumbnails after an edit
        ];
        if ($full) {
            $dto['mime'] = $isImage ? Library::IMAGES[$ext] : (@(new \finfo(FILEINFO_MIME_TYPE))->file($real) ?: null);
        }

        return $dto;
    }
}
