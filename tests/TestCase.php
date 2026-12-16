<?php

namespace Treconyl\ApexFinder\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Orchestra\Testbench\TestCase as Orchestra;
use Treconyl\ApexFinder\ApexFinder;
use Treconyl\ApexFinder\ApexFinderServiceProvider;

abstract class TestCase extends Orchestra
{
    protected string $disk;

    /** A directory next to the disk root, used as "outside data" in escape tests. */
    protected string $outside;

    protected function getPackageProviders($app): array
    {
        return [ApexFinderServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'apexfinder-'.bin2hex(random_bytes(5));
        $this->disk = $tmp.DIRECTORY_SEPARATOR.'public';
        $this->outside = $tmp.DIRECTORY_SEPARATOR.'secret';
        mkdir($this->disk, 0777, true);
        mkdir($this->outside, 0777, true);
        file_put_contents($this->outside.DIRECTORY_SEPARATOR.'keys.txt', 'TOP-SECRET');

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('filesystems.disks.public', ['driver' => 'local', 'root' => $this->disk, 'url' => 'http://localhost/storage', 'visibility' => 'public']);
        $app['config']->set('apexfinder.chunk_path', $tmp.DIRECTORY_SEPARATOR.'chunks');
    }

    protected function setUp(): void
    {
        parent::setUp();
        ApexFinder::authorizeUsing(null);
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    protected function tearDown(): void
    {
        $tmp = dirname($this->disk);
        parent::tearDown();
        $this->rmrf($tmp);
    }

    private function rmrf(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $f = $dir.DIRECTORY_SEPARATOR.$name;
            // Junctions/links: remove the link, never its target.
            if (is_link($f) || (is_dir($f) && realpath($f) !== realpath($dir).DIRECTORY_SEPARATOR.$name)) {
                @rmdir($f) || @unlink($f);
            } elseif (is_dir($f)) {
                $this->rmrf($f);
            } else {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }

    /** Path inside the images resource folder. */
    protected function img(string $rel = ''): string
    {
        return $this->disk.DIRECTORY_SEPARATOR.'images'.($rel === '' ? '' : DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel));
    }

    protected function plant(string $rel, string $content): string
    {
        $path = $this->img($rel);
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);

        return $path;
    }

    protected function jpeg(int $w = 40, int $h = 30, string $append = ''): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
        imagefilledrectangle($im, 0, 0, intdiv($w, 2), $h, imagecolorallocate($im, 20, 20, 200));
        ob_start();
        imagejpeg($im, null, 90);

        return ob_get_clean().$append;
    }

    protected function png(int $w = 40, int $h = 30): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return ob_get_clean();
    }

    /** Fake files keep their tmpfile() handle; holding them here stops GC from deleting the file mid-request. */
    private array $keep = [];

    protected function upload(string $name, string $content): UploadedFile
    {
        return $this->keep[] = UploadedFile::fake()->createWithContent($name, $content);
    }

    /** Make a directory link: a symlink where allowed, else a Windows junction (no admin rights needed). */
    protected function link(string $target, string $link): void
    {
        if (! @symlink($target, $link)) {
            exec('cmd /c mklink /J '.escapeshellarg($link).' '.escapeshellarg($target), $o, $rc);
            if ($rc !== 0) {
                $this->markTestSkipped('This OS cannot create directory links.');
            }
        }
    }
}
