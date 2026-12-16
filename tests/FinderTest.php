<?php

namespace Treconyl\ApexFinder\Tests;

class FinderTest extends TestCase
{
    private const API = '/apexfinder/api/';

    public function test_list_hides_internal_entries_sorts_pages_and_searches(): void
    {
        $this->plant('b.jpg', $this->jpeg());
        $this->plant('a.jpg', $this->jpeg(10, 10));
        $this->plant('c.png', $this->png());
        $this->plant('notes.php', '<?php');
        $this->plant('.htaccess', 'x');
        $this->plant('_thumbs/t.jpg', $this->jpeg());
        $this->plant('.thumbs/s/x.jpg', $this->jpeg());
        $this->plant('san-pham/may-khoan.jpg', $this->jpeg());
        $this->plant('san-pham/sub/may-khoan-2.jpg', $this->jpeg());

        $res = $this->getJson(self::API.'list?sort=name&per_page=2')->assertOk();
        $this->assertSame(['san-pham'], array_column($res->json('folders'), 'name'));
        $this->assertTrue($res->json('folders.0.has_children'));
        $this->assertSame(['a.jpg', 'b.jpg'], array_column($res->json('files'), 'name'));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2, 'truncated' => false], $res->json('meta'));
        $this->assertSame('http://localhost/storage/images/a.jpg', $res->json('files.0.url'));
        $this->assertSame([10, 10], [$res->json('files.0.width'), $res->json('files.0.height')]);

        $this->assertSame(['c.png'], array_column($this->getJson(self::API.'list?sort=name&per_page=2&page=2')->json('files'), 'name'));
        $this->assertSame(['c.png', 'b.jpg', 'a.jpg'], array_column($this->getJson(self::API.'list?sort=name&order=desc')->json('files'), 'name'));

        // Search is recursive below the current folder and accent-insensitive ("máy khoan" finds "may-khoan").
        $hits = $this->getJson(self::API.'list?q='.urlencode('máy khoan'))->assertOk()->json('files');
        $this->assertEqualsCanonicalizing(['san-pham/may-khoan.jpg', 'san-pham/sub/may-khoan-2.jpg'], array_column($hits, 'path'));
        $this->assertSame(['san-pham'], array_column($this->getJson(self::API.'folders')->json('folders'), 'path'));
    }

    public function test_folders_are_created_with_slug_names(): void
    {
        $this->postJson(self::API.'folder', ['name' => 'Sản phẩm mới'])->assertStatus(201)->assertJsonPath('path', 'san-pham-moi');
        $this->postJson(self::API.'folder', ['folder' => 'san-pham-moi', 'name' => 'Ảnh 2026'])->assertStatus(201)->assertJsonPath('path', 'san-pham-moi/anh-2026');
        $this->postJson(self::API.'folder', ['name' => 'san pham moi'])->assertStatus(422);
        $this->postJson(self::API.'folder', ['name' => '!!!'])->assertStatus(422);
        $this->assertDirectoryExists($this->img('san-pham-moi/anh-2026'));
    }

    public function test_upload_many_reencodes_resizes_and_keeps_unique_names(): void
    {
        config(['apexfinder.images.max_width' => 20, 'apexfinder.images.max_height' => 20]);
        $res = $this->post(self::API.'upload', ['files' => [
            $this->upload('Ảnh Sản Phẩm.JPG', $this->jpeg(80, 40)),
            $this->upload('ảnh sản phẩm.jpg', $this->jpeg()),
            $this->upload('bad.exe', 'MZ'),
        ]], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame(['anh-san-pham.jpg', 'anh-san-pham-1.jpg'], array_column($res->json('files'), 'name'));
        $this->assertSame([20, 10], [$res->json('files.0.width'), $res->json('files.0.height')]);
        $this->assertSame('bad.exe', $res->json('errors.0.name'));

        config(['apexfinder.images.convert_to_webp' => true]);
        $this->post(self::API.'upload', ['file' => $this->upload('x.png', $this->png())], ['Accept' => 'application/json'])
            ->assertStatus(201)->assertJsonPath('files.0.name', 'x.webp');
        $this->assertSame('image/webp', getimagesize($this->img('x.webp'))['mime']);

        // Files resource: stored as-is in its own folder.
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $this->post(self::API.'upload', ['resource' => 'files', 'file' => $this->upload('Báo giá.pdf', $pdf)], ['Accept' => 'application/json'])
            ->assertStatus(201)->assertJsonPath('files.0.url', 'http://localhost/storage/files/bao-gia.pdf');
        $this->assertSame($pdf, file_get_contents($this->disk.'/files/bao-gia.pdf'));
        // An image is not a "file" type.
        $this->post(self::API.'upload', ['resource' => 'files', 'file' => $this->upload('a.jpg', $this->jpeg())], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_upload_size_limit(): void
    {
        config(['apexfinder.resources.images.max_kb' => 1]);
        $this->post(self::API.'upload', ['file' => $this->upload('big.jpg', $this->jpeg(400, 400))], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.0.name', 'big.jpg');
    }

    public function test_video_chunked_upload_assembles_in_order(): void
    {
        $video = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat("\x01", 3000);
        $parts = str_split($video, 1100);
        $id = bin2hex(random_bytes(16));
        $send = fn (int $i, ?string $body = null) => $this->post(self::API.'chunk', ['resource' => 'videos', 'upload_id' => $id, 'index' => $i,
            'total' => count($parts), 'size' => strlen($video), 'name' => 'Giới thiệu.mp4', 'chunk' => $this->upload('blob', $body ?? $parts[$i])], ['Accept' => 'application/json']);

        $send(0)->assertOk()->assertJsonPath('received', 1);
        $send(2)->assertStatus(409); // out of order
        $send(1)->assertOk();
        $send(2)->assertStatus(201)->assertJsonPath('name', 'gioi-thieu.mp4')->assertJsonPath('url', 'http://localhost/storage/videos/gioi-thieu.mp4');
        $this->assertSame($video, file_get_contents($this->disk.'/videos/gioi-thieu.mp4'));
        $this->assertSame([], glob(config('apexfinder.chunk_path').'/*'));

        // Declared size over the limit is refused up front.
        config(['apexfinder.resources.videos.max_kb' => 1]);
        $send(0)->assertStatus(422);
    }

    public function test_rename_move_copy_delete(): void
    {
        $this->plant('a.jpg', $this->jpeg());
        $this->plant('b.jpg', $this->jpeg());
        mkdir($this->img('dest'));
        mkdir($this->img('dir/child'), 0777, true);

        $this->postJson(self::API.'rename', ['path' => 'a.jpg', 'name' => 'Ảnh đẹp'])->assertOk()->assertJsonPath('path', 'anh-dep.jpg');
        $this->postJson(self::API.'rename', ['path' => 'anh-dep.jpg', 'name' => 'b'])->assertStatus(422); // taken
        $this->postJson(self::API.'rename', ['path' => 'dir', 'name' => 'Thư mục'])->assertOk()->assertJsonPath('path', 'thu-muc');

        $this->postJson(self::API.'copy', ['paths' => ['anh-dep.jpg', 'b.jpg'], 'to' => 'dest'])->assertOk()->assertJsonPath('copied', ['dest/anh-dep.jpg', 'dest/b.jpg']);
        $this->postJson(self::API.'move', ['paths' => ['anh-dep.jpg', 'b.jpg'], 'to' => 'dest'])->assertOk()->assertJsonPath('moved', ['dest/anh-dep-1.jpg', 'dest/b-1.jpg']);
        $this->postJson(self::API.'move', ['paths' => ['thu-muc'], 'to' => 'thu-muc/child'])->assertStatus(422);
        $this->postJson(self::API.'move', ['paths' => ['thu-muc'], 'to' => 'dest'])->assertOk()->assertJsonPath('moved', ['dest/thu-muc']);
        $this->postJson(self::API.'delete', ['paths' => ['dest/b.jpg', 'dest/thu-muc']])->assertOk()->assertJsonPath('deleted', ['dest/b.jpg', 'dest/thu-muc']);
        $this->assertSame(['anh-dep-1.jpg', 'anh-dep.jpg', 'b-1.jpg'], array_values(array_diff(scandir($this->img('dest')), ['.', '..'])));
        $this->postJson(self::API.'delete', ['paths' => ['']])->assertStatus(422); // root is locked
        $this->postJson(self::API.'delete', ['paths' => []])->assertStatus(422);
    }

    public function test_image_edit_rotate_crop_resize_and_overwrite(): void
    {
        $this->plant('p.jpg', $this->jpeg(40, 30));
        $this->postJson(self::API.'edit', ['path' => 'p.jpg', 'rotate' => 90])->assertStatus(201)
            ->assertJsonPath('name', 'p-edited.jpg')->assertJsonPath('width', 30)->assertJsonPath('height', 40);
        $this->postJson(self::API.'edit', ['path' => 'p.jpg', 'crop' => ['x' => 5, 'y' => 5, 'width' => 20, 'height' => 10], 'name' => 'Cắt'])->assertStatus(201)
            ->assertJsonPath('name', 'cat.jpg')->assertJsonPath('width', 20)->assertJsonPath('height', 10);
        $this->postJson(self::API.'edit', ['path' => 'p.jpg', 'width' => 20, 'overwrite' => true])->assertOk()
            ->assertJsonPath('name', 'p.jpg')->assertJsonPath('width', 20)->assertJsonPath('height', 15);
        $this->postJson(self::API.'edit', ['path' => 'p.jpg', 'rotate' => 45])->assertStatus(422);
        $this->plant('d/x.pdf', '%PDF');
        $this->postJson(self::API.'edit', ['path' => 'd/x.pdf', 'rotate' => 90])->assertStatus(422);
    }

    public function test_thumbnails_are_cached_in_hidden_folder_and_refreshed(): void
    {
        $this->plant('big.png', $this->png(800, 400));
        $this->get(self::API.'thumb?path=big.png&size=s')->assertOk()->assertHeader('Content-Type', 'image/png');
        $cached = glob($this->img('.thumbs/s/*.png'));
        $this->assertCount(1, $cached);
        $this->assertSame([240, 120], array_slice(getimagesize($cached[0]), 0, 2));
        $this->assertSame([], array_column($this->getJson(self::API.'list')->json('folders'), 'name')); // .thumbs is hidden

        touch($cached[0], time() - 100);
        touch($this->img('big.png'), time());
        $this->get(self::API.'thumb?path=big.png&size=s')->assertOk();
        clearstatcache();
        $this->assertGreaterThanOrEqual(filemtime($this->img('big.png')), filemtime($cached[0]));
        $this->get(self::API.'thumb?path=missing.png')->assertStatus(404);
    }

    public function test_info(): void
    {
        $this->plant('x/p.jpg', $this->jpeg(12, 7));
        $this->getJson(self::API.'info?path=x/p.jpg')->assertOk()->assertJsonPath('mime', 'image/jpeg')
            ->assertJsonPath('width', 12)->assertJsonPath('folder', 'x');
        $this->getJson(self::API.'info?path=x')->assertOk()->assertJsonPath('type', 'folder');
        $this->getJson(self::API.'info?path=nope.jpg')->assertStatus(404);
    }

    public function test_quick_upload_answers_ckeditor_json_and_legacy_callback(): void
    {
        $this->post(self::API.'quick-upload', ['upload' => $this->upload('Dán.png', $this->png())], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['uploaded' => 1, 'fileName' => 'dan.png', 'url' => 'http://localhost/storage/images/dan.png']);
        $this->post(self::API.'quick-upload?type=Images', ['upload' => $this->upload('x.pdf', '%PDF-1.4')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('uploaded', 0)->assertJsonPath('error.message', 'Không cho phép tải lên tệp .pdf ở đây.');
        $this->post(self::API.'quick-upload?type=Files', ['upload' => $this->upload('x.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('url', 'http://localhost/storage/files/x.pdf');

        // CKEditor 4 upload tab: HTML that calls back into the editor dialog, values JSON-escaped.
        $html = $this->post(self::API.'quick-upload?CKEditorFuncNum=7&CKEditor=editor&langCode=vi', ['upload' => $this->upload('a.jpg', $this->jpeg())])
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertStringContainsString('window.parent.CKEDITOR.tools.callFunction(7, "http:\/\/localhost\/storage\/images\/a.jpg", "")', $html);
        $err = $this->post(self::API.'quick-upload?CKEditorFuncNum=7', ['upload' => $this->upload('</script>.jpg', 'nope')])->getContent();
        $this->assertStringContainsString('callFunction(7, "", "', $err);
        $this->assertStringNotContainsString('</script>.jpg', $err);
    }

    public function test_page_renders_config_for_picker_and_ckeditor(): void
    {
        $html = $this->get('/apexfinder?CKEditor=editor&CKEditorFuncNum=3&langCode=vi&type=Files')->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')->getContent();
        preg_match('#<script id="apexfinder-config" type="application/json">(.*?)</script>#s', $html, $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame(3, $cfg['ckFuncNum']);
        $this->assertTrue($cfg['picker']);
        $this->assertSame('files', $cfg['resource']);
        $this->assertSame(['images', 'videos', 'files'], array_column($cfg['resources'], 'key'));
        $this->assertSame('http://localhost/apexfinder/api', $cfg['api']);
        $this->assertFalse($this->get('/apexfinder')->assertOk()->viewData('config')['picker']);
    }

    public function test_doctor_command_reports(): void
    {
        $this->artisan('apexfinder:doctor')->expectsOutputToContain('GD extension')->assertExitCode(1); // no public/storage link in testbench
        $this->assertDirectoryExists($this->disk.'/videos');
    }
}
