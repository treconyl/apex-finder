<?php

namespace Treconyl\ApexFinder\Tests;

use Illuminate\Support\Facades\Auth;
use Treconyl\ApexFinder\ApexFinder;

class SecurityTest extends TestCase
{
    private const API = '/apexfinder/api/';

    public function test_traversal_and_hidden_paths_are_refused(): void
    {
        $this->plant('ok/a.jpg', $this->jpeg());
        $bad = ['..', '../', 'ok/../..', '../secret', '..\\secret', 'ok\\..\\..', 'C:/Windows', '/etc', '%2e%2e', 'ok/%2e%2e',
            '.thumbs', '_thumbs', "o\0k", "ok/\x01", '.git', 'ok/ . /x', 'ok/...', ['ok']];
        foreach ($bad as $p) {
            $this->getJson(self::API.'list?'.http_build_query(['folder' => $p]))->assertStatus(422);
            $this->getJson(self::API.'info?'.http_build_query(['path' => $p]))->assertStatus(422);
            $this->postJson(self::API.'rename', ['path' => $p, 'name' => 'x'])->assertStatus(422);
            $this->postJson(self::API.'delete', ['paths' => [$p]])->assertStatus(422);
            $this->postJson(self::API.'move', ['paths' => ['ok/a.jpg'], 'to' => $p])->assertStatus(422);
            $this->post(self::API.'upload', ['folder' => $p, 'file' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json'])->assertStatus(422);
        }
        // Resource keys are config keys, never paths.
        $this->getJson(self::API.'list?resource=..')->assertStatus(404);
        $this->getJson(self::API.'list?resource=../secret')->assertStatus(404);

        $this->assertFileExists($this->outside.'/keys.txt');
        $this->assertFileExists($this->img('ok/a.jpg'));
    }

    public function test_disguised_php_uploads_are_refused_or_neutralised(): void
    {
        $payload = '<?php system($_GET["c"]); ?>';
        $cases = [
            'shell.php' => $this->jpeg(),           // blocked extension even with image bytes
            'shell.phtml' => $this->jpeg(),
            'shell.phar' => $this->jpeg(),
            '.htaccess' => 'AddType application/x-httpd-php .jpg',
            'shell.jpg' => $payload,                 // image extension, PHP content
            'shell.gif' => 'GIF89a'.$payload,        // magic bytes + PHP, not a decodable image
        ];
        foreach ($cases as $name => $content) {
            $this->post(self::API.'upload', ['file' => $this->upload($name, $content)], ['Accept' => 'application/json'])
                ->assertStatus(422)->assertJsonPath('files', []);
        }

        // Even if a site lists php/html in its allowed types by mistake, the hard block list still refuses them.
        config(['apexfinder.resources.images.types.php' => ['text/x-php', 'text/plain'], 'apexfinder.resources.images.types.html' => ['text/html']]);
        foreach (['shell.php' => $payload, 'page.html' => '<html><script>alert(1)</script></html>'] as $name => $content) {
            $this->post(self::API.'upload', ['file' => $this->upload($name, $content)], ['Accept' => 'application/json'])->assertStatus(422);
        }

        // A real JPEG carrying a PHP payload, with a double extension: stored under a slug name and re-encoded.
        $res = $this->post(self::API.'upload', ['file' => $this->upload('shell.php.jpg', $this->jpeg(40, 30, $payload))], ['Accept' => 'application/json'])
            ->assertStatus(201)->assertJsonPath('files.0.name', 'shell-php.jpg');
        $stored = (string) file_get_contents($this->img('shell-php.jpg'));
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertSame([], array_values(array_filter(scandir($this->img()), fn ($f) => str_contains($f, '.php') || str_contains($f, 'htaccess'))));

        // Renaming cannot change the extension either.
        $this->postJson(self::API.'rename', ['path' => 'shell-php.jpg', 'name' => 'run.php'])->assertOk()->assertJsonPath('name', 'run.jpg');
        $this->postJson(self::API.'rename', ['path' => 'run.jpg', 'name' => '.htaccess'])->assertOk()->assertJsonPath('name', 'htaccess.jpg');
        $this->assertNotNull($res);
    }

    public function test_rename_never_replaces_a_file_that_differs_only_in_case(): void
    {
        // Production disks are case-sensitive: old CKFinder uploads such as "Logo.jpg" can sit next to "logo.jpg".
        mkdir($this->img('cs'), 0777, true);
        if (PHP_OS_FAMILY === 'Windows') {
            exec('fsutil file setCaseSensitiveInfo '.escapeshellarg($this->img('cs')).' enable', $o, $rc);
        }
        $this->plant('cs/Logo.jpg', $this->jpeg(10, 10));
        $this->plant('cs/logo.jpg', $this->jpeg(20, 20));
        if (count(array_diff(scandir($this->img('cs')), ['.', '..'])) !== 2) {
            $this->markTestSkipped('This disk is not case-sensitive.');
        }
        $this->postJson(self::API.'rename', ['path' => 'cs/Logo.jpg', 'name' => 'logo'])->assertStatus(422);
        $this->assertSame([20, 20], array_slice(getimagesize($this->img('cs/logo.jpg')), 0, 2));
        $this->assertFileExists($this->img('cs/Logo.jpg'));
    }

    public function test_symlink_escape_is_refused(): void
    {
        mkdir($this->img('box'), 0777, true);
        $this->link($this->outside, $this->img('escape'));
        $this->link($this->outside, $this->img('box/inner'));
        $this->plant('box/a.jpg', $this->jpeg());

        // The link is not listed, cannot be opened, written to, read or deleted through.
        $this->getJson(self::API.'list')->assertOk()->assertJsonMissing(['name' => 'escape']);
        $this->getJson(self::API.'list?folder=escape')->assertStatus(422);
        $this->getJson(self::API.'info?path=escape/keys.txt')->assertStatus(422);
        $this->getJson(self::API.'thumb?path=escape/keys.txt')->assertStatus(422);
        $this->post(self::API.'upload', ['folder' => 'escape', 'file' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json'])->assertStatus(422);
        $this->postJson(self::API.'folder', ['folder' => 'escape', 'name' => 'x'])->assertStatus(422);
        $this->postJson(self::API.'delete', ['paths' => ['escape']])->assertStatus(422);
        $this->postJson(self::API.'move', ['paths' => ['box/a.jpg'], 'to' => 'escape'])->assertStatus(422);
        $this->getJson(self::API.'list?q=keys')->assertOk()->assertJsonPath('files', []);

        // Copying a folder skips links inside it; deleting it removes the link, not the outside data.
        $this->postJson(self::API.'copy', ['paths' => ['box'], 'to' => ''])->assertOk()->assertJsonPath('copied', ['box-1']);
        $this->assertFileExists($this->img('box-1/a.jpg'));
        $this->assertFileDoesNotExist($this->img('box-1/inner/keys.txt'));
        $this->postJson(self::API.'delete', ['paths' => ['box']])->assertOk();
        $this->assertFileDoesNotExist($this->img('box'));
        $this->assertSame('TOP-SECRET', file_get_contents($this->outside.'/keys.txt'));
    }

    public function test_svg_is_blocked_unless_opted_in_and_then_sanitised(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="5" height="5" fill="red"/>'
            .'<foreignObject><iframe src="https://evil"/></foreignObject><use href="https://evil/x.svg#a"/></svg>';
        $this->post(self::API.'upload', ['file' => $this->upload('logo.svg', $svg)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->plant('old.svg', $svg); // an existing SVG is not listed or served either
        $this->getJson(self::API.'list')->assertJsonMissing(['name' => 'old.svg']);
        $this->getJson(self::API.'info?path=old.svg')->assertStatus(422);

        config(['apexfinder.allow_svg' => true]);
        $this->post(self::API.'upload', ['file' => $this->upload('logo.svg', $svg)], ['Accept' => 'application/json'])->assertStatus(201);
        $clean = (string) file_get_contents($this->img('logo.svg'));
        $this->assertStringContainsString('<rect', $clean);
        foreach (['script', 'onload', 'foreignObject', 'iframe', 'evil'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $clean);
        }
        $xxe = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>';
        $this->post(self::API.'upload', ['file' => $this->upload('xxe.svg', $xxe)], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_image_bigger_than_memory_limit_is_refused_not_fatal(): void
    {
        // 36 MP (under the 40 MP cap) in ~100 KB: decoding needs ~180 MB, more than a 128M memory_limit. Built row by row.
        [$w, $h] = [6000, 6000];
        $z = deflate_init(ZLIB_ENCODING_DEFLATE);
        $idat = '';
        $row = str_repeat("\0", $w * 3 + 1);
        for ($y = 0; $y < $h; $y++) {
            $idat .= deflate_add($z, $row, ZLIB_NO_FLUSH);
        }
        $idat .= deflate_add($z, '', ZLIB_FINISH);
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)).$chunk('IDAT', $idat).$chunk('IEND', '');

        $old = ini_set('memory_limit', '128M');
        try {
            $this->post(self::API.'upload', ['file' => $this->upload('bomb.png', $png)], ['Accept' => 'application/json'])->assertStatus(422);
        } finally {
            ini_set('memory_limit', $old);
        }
        $this->assertSame(['.', '..'], scandir($this->img()));
    }

    public function test_non_images_disguised_as_images_are_refused(): void
    {
        $cases = [
            'photo.png' => 'just some text',
            'photo.jpg' => $this->png(),             // real PNG named .jpg: sniffed type must match the extension
            'photo.webp' => '%PDF-1.4 fake',
        ];
        foreach ($cases as $name => $content) {
            $this->post(self::API.'upload', ['file' => $this->upload($name, $content)], ['Accept' => 'application/json'])->assertStatus(422);
        }
        // Non-image types are sniffed too: a script renamed .pdf / .zip is refused in the files resource.
        foreach (['doc.pdf' => '<?php echo 1;', 'pack.zip' => '<html><script>alert(1)</script></html>', 'report.docx' => $this->jpeg()] as $name => $content) {
            $this->post(self::API.'upload', ['resource' => 'files', 'file' => $this->upload($name, $content)], ['Accept' => 'application/json'])->assertStatus(422);
        }
        $this->assertDirectoryDoesNotExist($this->disk.'/files/doc.pdf');
        // A fake video is refused on its first chunk, before the rest is sent.
        $this->post(self::API.'chunk', ['resource' => 'videos', 'upload_id' => str_repeat('a', 32), 'index' => 0, 'total' => 2, 'size' => 20, 'name' => 'clip.mp4',
            'chunk' => $this->upload('blob', '<html>not a video</html>')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(['.', '..'], scandir($this->img()));
    }

    public function test_csrf_is_enforced_on_web_routes(): void
    {
        $this->app['env'] = 'local'; // the CSRF middleware skips itself only while running unit tests
        $this->postJson(self::API.'folder', ['name' => 'x'])->assertStatus(419);
        $this->post(self::API.'quick-upload', ['upload' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json'])->assertStatus(419);

        // With the session token it passes.
        $this->withSession(['_token' => 'tok'])->postJson(self::API.'folder', ['name' => 'x'], ['X-CSRF-TOKEN' => 'tok'])->assertStatus(201);
        // CKEditor 4 double-submit: field must equal cookie.
        $t = str_repeat('c', 40);
        $this->post(self::API.'quick-upload', ['ckCsrfToken' => $t, 'upload' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json', 'Cookie' => 'ckCsrfToken='.$t])
            ->assertOk()->assertJsonPath('uploaded', 1);
        $this->post(self::API.'quick-upload', ['ckCsrfToken' => $t, 'upload' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json', 'Cookie' => 'ckCsrfToken='.str_repeat('d', 40)])
            ->assertStatus(419)->assertJsonPath('uploaded', 0);
    }

    public function test_guests_are_refused(): void
    {
        Auth::forgetUser();
        $this->getJson(self::API.'list')->assertStatus(401);
        $this->postJson(self::API.'delete', ['paths' => ['a']])->assertStatus(401);
    }

    public function test_authorization_callback_gate_and_folder_rules(): void
    {
        $this->plant('locked/a.jpg', $this->jpeg());
        config(['apexfinder.rules' => ['images/locked' => ['deny' => ['delete', 'rename']], 'images/docs' => ['types' => ['png']]]]);
        $this->postJson(self::API.'delete', ['paths' => ['locked/a.jpg']])->assertStatus(403);
        $this->postJson(self::API.'rename', ['path' => 'locked/a.jpg', 'name' => 'b'])->assertStatus(403);
        $this->getJson(self::API.'list?folder=locked')->assertOk()->assertJsonPath('can.delete', false)->assertJsonPath('can.upload', true);
        mkdir($this->img('docs'));
        $this->post(self::API.'upload', ['folder' => 'docs', 'file' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json'])->assertStatus(422);

        ApexFinder::authorizeUsing(fn ($request, string $action, string $scope) => $action === 'view');
        $this->getJson(self::API.'list')->assertOk();
        $this->postJson(self::API.'folder', ['name' => 'x'])->assertStatus(403);

        ApexFinder::authorizeUsing(null);
        config(['apexfinder.gate' => 'manage-files']);
        \Illuminate\Support\Facades\Gate::define('manage-files', fn ($user, string $action, string $scope) => $scope !== 'images/locked');
        $this->getJson(self::API.'list?folder=locked')->assertStatus(403);
        $this->getJson(self::API.'list')->assertOk();
    }

    public function test_folder_rules_cannot_be_bypassed_through_a_parent_folder(): void
    {
        $this->plant('banners/a.jpg', $this->jpeg());
        $this->plant('top/locked/b.jpg', $this->jpeg());
        mkdir($this->img('dest'));
        config(['apexfinder.rules' => ['images/banners*' => ['deny' => ['delete', 'rename', 'move']], 'images/top/locked' => ['deny' => ['delete', 'move']]]]);
        $this->postJson(self::API.'delete', ['paths' => ['banners']])->assertStatus(403);
        $this->postJson(self::API.'rename', ['path' => 'banners', 'name' => 'x'])->assertStatus(403);
        $this->postJson(self::API.'move', ['paths' => ['banners'], 'to' => 'dest'])->assertStatus(403);
        $this->postJson(self::API.'delete', ['paths' => ['top']])->assertStatus(403);
        $this->postJson(self::API.'move', ['paths' => ['top'], 'to' => 'dest'])->assertStatus(403);
        $this->assertFileExists($this->img('banners/a.jpg'));
        $this->assertFileExists($this->img('top/locked/b.jpg'));
        $this->postJson(self::API.'rename', ['path' => 'top', 'name' => 'top2'])->assertOk(); // rename is not denied below "top"
    }

    public function test_write_routes_are_rate_limited(): void
    {
        config(['apexfinder.rate_limits.write' => 2]);
        $this->postJson(self::API.'folder', ['name' => 'a'])->assertStatus(201);
        $this->postJson(self::API.'folder', ['name' => 'b'])->assertStatus(201);
        $this->postJson(self::API.'folder', ['name' => 'c'])->assertStatus(429);
    }
}
