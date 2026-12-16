<?php

namespace Treconyl\ApexFinder\Support;

use GdImage;
use Treconyl\ApexFinder\ApexFinder;

/** GD-only image work (GD ships with almost every shared host; no Imagick or extra package needed). */
final class Images
{
    // Refuse to decode anything bigger: GD needs ~5 bytes per pixel, so 40 MP is ~200 MB of memory.
    public const MAX_PIXELS = 40_000_000;

    /** Decode an image file, applying the EXIF orientation of JPEGs (re-encoding drops EXIF). */
    public static function load(string $path): GdImage
    {
        $info = @getimagesize($path);
        abort_unless($info && $info[0] > 0 && $info[1] > 0, 422, ApexFinder::t('not_image'));
        abort_if($info[0] * $info[1] > self::MAX_PIXELS, 422, ApexFinder::t('too_many_pixels'));
        self::room($info[0], $info[1]);
        $img = @imagecreatefromstring((string) file_get_contents($path));
        abort_unless($img instanceof GdImage, 422, ApexFinder::t('not_image'));

        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            // shortcut: mirrored orientations (2, 4, 5, 7) are ignored; phones only write 1, 3, 6, 8.
            $angle = [3 => 180, 6 => -90, 8 => 90][(int) (@exif_read_data($path)['Orientation'] ?? 1)] ?? 0;
            if ($angle !== 0) {
                $img = self::rotate($img, $angle);
            }
        }

        return $img;
    }

    /** Degrees counter-clockwise, as GD counts. */
    public static function rotate(GdImage $img, int $angle): GdImage
    {
        self::room(imagesx($img), imagesy($img));
        $out = imagerotate($img, $angle, imagecolorallocatealpha($img, 0, 0, 0, 127));
        abort_unless($out instanceof GdImage, 500, ApexFinder::t('edit_failed'));
        imagealphablending($out, false);
        imagesavealpha($out, true);

        return $out;
    }

    public static function crop(GdImage $img, int $x, int $y, int $w, int $h): GdImage
    {
        $iw = imagesx($img);
        $ih = imagesy($img);
        $x = max(0, min($x, $iw - 1));
        $y = max(0, min($y, $ih - 1));
        $w = max(1, min($w, $iw - $x));
        $h = max(1, min($h, $ih - $y));
        self::room($w, $h);
        $out = imagecrop($img, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
        abort_unless($out instanceof GdImage, 500, ApexFinder::t('edit_failed'));

        return $out;
    }

    public static function resize(GdImage $img, int $w, int $h): GdImage
    {
        self::room($w, $h);
        $out = imagecreatetruecolor(max(1, $w), max(1, $h));
        imagealphablending($out, false);
        imagesavealpha($out, true);
        // imagefilledrectangle, not imagefill: flood fill allocates a second image-sized buffer.
        imagefilledrectangle($out, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img));

        return $out;
    }

    /** Scale down (never up) to fit inside $maxW x $maxH; null means no limit on that side. */
    public static function fit(GdImage $img, ?int $maxW, ?int $maxH): GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1, $maxW ? $maxW / $w : 1, $maxH ? $maxH / $h : 1);

        return $scale < 1 ? self::resize($img, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))) : $img;
    }

    /** Refuse a new $w x $h image that would not fit in memory_limit: running out is a fatal error no handler can answer. */
    private static function room(int $w, int $h): void
    {
        $limit = Library::iniBytes((string) ini_get('memory_limit'));
        abort_if($limit > 0 && memory_get_usage(true) + $w * $h * 5 > $limit, 422, ApexFinder::t('no_memory'));
    }

    /** Encode to $ext and write atomically (temp file + rename), so a failed write never leaves half a file. */
    public static function save(GdImage $img, string $ext, string $path): void
    {
        $q = max(1, min(100, (int) config('apexfinder.images.quality', 85)));
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        imagesavealpha($img, true);
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg(self::flatten($img), $tmp, $q),
            'png' => imagepng($img, $tmp, 6),
            'gif' => imagegif($img, $tmp),
            'webp' => imagewebp($img, $tmp, $q),
            default => false,
        };
        if (! $ok || ! @rename($tmp, $path)) {
            @unlink($tmp);
            abort(500, ApexFinder::t('write_failed'));
        }
    }

    /** JPEG has no alpha: paint transparent pixels white instead of black. */
    private static function flatten(GdImage $img): GdImage
    {
        self::room(imagesx($img), imagesy($img));
        $out = imagecreatetruecolor(imagesx($img), imagesy($img));
        imagefilledrectangle($out, 0, 0, imagesx($img) - 1, imagesy($img) - 1, imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));

        return $out;
    }
}
