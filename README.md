# ApexFinder

![PHP](https://img.shields.io/badge/PHP-%5E8.2-777bb4) ![Laravel](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-ff2d20) ![License](https://img.shields.io/badge/license-MIT-green) ![Part of](https://img.shields.io/badge/Apex%20SEO%20Master-family-4f46e5)

Trình quản lý tệp và ảnh tự host cho Laravel, thuộc bộ **Apex SEO Master**. Thay thế CKFinder: cài bằng composer, không cần Node trên website.

A self-hosted file and image manager for Laravel, part of the **Apex SEO Master** family. A drop-in replacement for CKFinder: installed with composer, no Node needed on the site.

[Tiếng Việt](#tiếng-việt) · [English](#english)

![ApexFinder, light](docs/screenshot-light.png)

---

## Tiếng Việt

### Tính năng

- Ba khu vực riêng: **Hình ảnh** (`images/`), **Video** (`videos/`), **Tệp** (`files/`), đúng các thư mục CKFinder đã dùng, nên ảnh cũ hiện ra ngay, không cần chuyển dữ liệu.
- Thư mục con, đường dẫn, xem dạng lưới hoặc danh sách, tìm kiếm (cả thư mục con, không cần gõ dấu), sắp xếp.
- Chọn nhiều tệp (Ctrl, Shift), phím tắt, menu chuột phải, kéo thả để tải lên hoặc chuyển thư mục.
- Tải lên nhiều tệp có thanh tiến trình; video và tệp lớn được chia nhỏ, nên không vướng giới hạn của PHP.
- Ảnh được mã hoá lại khi tải lên (xoá mã độc ẩn), tự thu nhỏ ảnh quá lớn, tuỳ chọn đổi sang WebP.
- Sửa ảnh: cắt, xoay, đổi kích thước; lưu thành ảnh mới hoặc ghi đè.
- Thông tin tệp hiện khi chọn một tệp, sao chép đường dẫn; Enter để chọn, Esc để huỷ; sáng/tối theo hệ điều hành (ép bằng `?theme=light` hoặc `?theme=dark` trên đường dẫn); dùng được trên điện thoại.
- Chế độ chọn ảnh cho CKEditor 4, CKEditor 5, Tiptap và ô nhập ảnh đại diện.

### Yêu cầu

PHP 8.2 trở lên với `gd` và `fileinfo` (có sẵn trên hầu hết hosting), Laravel 11, 12 hoặc 13.

### Cài đặt

1. Thêm kho vào `composer.json` của website:

   ```json
   "repositories": [
       { "type": "vcs", "url": "git@github.com:treconyl/apex-finder.git" }
   ]
   ```

2. Cài và xuất bản tệp giao diện:

   ```bash
   composer require treconyl/apex-finder
   php artisan vendor:publish --tag=apexfinder-assets
   php artisan vendor:publish --tag=apexfinder-config   # tuỳ chọn, để sửa cấu hình
   php artisan storage:link                              # bỏ qua nếu đã có public/storage
   php artisan apexfinder:doctor                         # kiểm tra máy chủ
   ```

3. Mở `https://ten-mien/apexfinder` khi đã đăng nhập.

Khi cập nhật: `composer update treconyl/apex-finder`. Tệp giao diện tự làm mới nhờ thẻ `laravel-assets` (có sẵn trong `post-update-cmd` của Laravel); nếu website đã bỏ dòng đó, chạy `php artisan vendor:publish --tag=apexfinder-assets --force`.

### Thay CKFinder

Chỉ đổi cấu hình CKEditor 4, không đổi dữ liệu. Hướng dẫn chi tiết từng tệp cho laravel-base: [docs/migrate-from-ckfinder.md](docs/migrate-from-ckfinder.md).

### Cấu hình

Xem phần [Configuration](#configuration) (bảng dùng chung hai ngôn ngữ).

### Bảo mật

Xem phần [Security](#security).

---

## English

### Features

- Three sections: **Images** (`images/`), **Videos** (`videos/`), **Files** (`files/`), the same folders CKFinder used, so existing content shows up with no migration.
- Subfolders, breadcrumb, grid/list view, recursive accent-insensitive search, sorting.
- Multi-select (Ctrl, Shift), keyboard navigation, context menu, drag and drop to upload or to move.
- Multi-file uploads with progress; videos and big files upload in chunks, so PHP's limits only cap one chunk.
- Images are re-encoded on upload (strips hidden payloads), scaled down when too large, optionally converted to WebP.
- Image editor: crop, rotate, resize; save as a new file or overwrite.
- File details while one file is selected, copy URL; Enter chooses, Esc cancels; light/dark follows the OS (force it with `?theme=light` or `?theme=dark` on the URL); responsive, keyboard and screen-reader friendly.
- Picker mode for CKEditor 4, CKEditor 5, Tiptap and plain image inputs.

### Requirements

PHP ^8.2 with `ext-gd` and `ext-fileinfo`; Laravel 11, 12 or 13 (from `composer.json`).

### Installation

```bash
# composer.json: "repositories": [{ "type": "vcs", "url": "git@github.com:treconyl/apex-finder.git" }]
composer require treconyl/apex-finder
php artisan vendor:publish --tag=apexfinder-assets
php artisan vendor:publish --tag=apexfinder-config   # optional
php artisan storage:link                              # skip if public/storage exists
php artisan apexfinder:doctor
```

Open `/apexfinder` while signed in.

`apexfinder:doctor` checks the `public/storage` link, that every resource folder and the chunk folder are writable, GD (and WebP), fileinfo, exif, `upload_max_filesize`, `post_max_size` and the chunk size in use. It exits with 1 when something must be fixed.

Recommended `php.ini`: `upload_max_filesize = 16M`, `post_max_size = 20M`. Videos up to 200 MB still work with smaller values because they are sent in chunks of `min(8 MB, upload_max_filesize, post_max_size - 64 KB)`.

### Configuration

`config/apexfinder.php` (publish with `--tag=apexfinder-config`):

| Key | Default | Meaning |
|---|---|---|
| `disk` | `public` (`APEXFINDER_DISK`) | Local-driver disk. `public` = `storage/app/public`, served at `/storage`. |
| `root` | `''` (`APEXFINDER_ROOT`) | Folder on the disk that holds the resource folders. |
| `resources.images.folder` | `images` (`APEXSEO_MEDIA_PATH`) | Shared with the Apex SEO Master connector. |
| `resources.videos.folder` | `videos` (`APEXFINDER_VIDEOS_PATH`) | mp4, webm, mov; 200 MB. |
| `resources.files.folder` | `files` (`APEXFINDER_FILES_PATH`) | pdf, docx, xlsx, pptx, zip; 20 MB. |
| `resources.*.types` / `max_kb` | see file | Allowed extensions with the MIME types their content must sniff as; size cap. |
| `route.prefix` / `route.middleware` / `route.name` | `apexfinder` (`APEXFINDER_PREFIX`) / `['web','auth']` / `apexfinder.` | Where it mounts and the auth/permission middleware the site plugs in. The default lets in every user of the default guard: on a site with customer accounts, set the admin middleware (or a `gate`) before deploying. |
| `gate` | `null` (`APEXFINDER_GATE`) | Gate ability checked with `[$action, "$resource/$folder"]`. |
| `rate_limits.read` / `write` | 600 / 300 per minute | Per user or IP. |
| `images.max_width` / `max_height` / `quality` | 3200 / 2440 / 85 | Uploads are scaled down to fit. |
| `images.convert_to_webp` | `false` | Store JPEG/PNG uploads as WebP. |
| `images.thumbs` | `['s' => 240, 'm' => 640]` | Thumbnail boxes, cached in a hidden `.thumbs/` folder. |
| `allow_svg` | `false` | Opt-in SVG uploads, rewritten by an allow-list sanitiser. |
| `quick_upload_folder` | `''` | Where editor paste/drop uploads land. |
| `rules` | `[]` | Per-folder rules on `"{resource}/{folder}"`: `deny` actions, narrower `types`. |
| `chunk_path` | `storage/app/apexfinder-chunks` | Unfinished chunked uploads (outside the public disk). |
| `locale` | `vi` | `vi` or `en`. |

A closure instead of a gate:

```php
// AppServiceProvider::boot()
\Treconyl\ApexFinder\ApexFinder::authorizeUsing(fn ($request, string $action, string $scope) => $request->user()->isAdmin());
```

### Editor integrations

**CKEditor 4** (replaces CKFinder by changing the editor config only):

```js
CKEDITOR.replace('editor', {
    filebrowserBrowseUrl: '{{ route('apexfinder.page', ['type' => 'files']) }}',
    filebrowserImageBrowseUrl: '{{ route('apexfinder.page', ['type' => 'images']) }}',
    filebrowserUploadUrl: '{{ route('apexfinder.quick-upload', ['type' => 'files']) }}',
    filebrowserImageUploadUrl: '{{ route('apexfinder.quick-upload', ['type' => 'images']) }}',
    uploadUrl: '{{ route('apexfinder.quick-upload', ['type' => 'images', 'responseType' => 'json']) }}', // paste / drag-drop
    fileTools_requestHeaders: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
});
```

The browse window returns the URL with `window.opener.CKEDITOR.tools.callFunction(CKEditorFuncNum, url)`. The Upload tab gets CKEditor's `callFunction` HTML answer; paste and drag-drop get `{uploaded, fileName, url}`.

**CKEditor 5** (CDN/UMD build, no bundler needed):

```html
<script src="{{ asset('vendor/apexfinder/apexfinder-popup.js') }}"></script>
<script src="{{ asset('vendor/apexfinder/ckeditor5.js') }}"></script>
<script>
ClassicEditor.create(el, {
    extraPlugins: [ApexFinderCK5({ url: '{{ route('apexfinder.page') }}', uploadUrl: '{{ route('apexfinder.quick-upload') }}', csrf: '{{ csrf_token() }}' })],
    toolbar: [/* ... */ 'apexFinder'],
});
</script>
```

**Tiptap** (`dist/tiptap.js`, an ES module with bare `@tiptap/core` and `@tiptap/pm/state` imports, so import it from your bundler, not from a URL):

```js
import { ApexFinder } from '../../vendor/treconyl/apex-finder/dist/tiptap.js'; // path from resources/js
new Editor({ extensions: [StarterKit, Image, ApexFinder.configure({ url: '/apexfinder', uploadUrl: '/apexfinder/api/quick-upload', csrf })] });
editor.commands.openApexFinder(); // toolbar button; pasted/dropped images upload automatically
```

**Any image input**:

```html
<script src="{{ asset('vendor/apexfinder/apexfinder-popup.js') }}"></script>
<script>
ApexFinder.popup({ url: '{{ route('apexfinder.page') }}', resource: 'images', multiple: false,
    onSelect: (files) => { document.querySelector('#thumbnail').value = files[0].url; } });
</script>
```

### Replacing CKFinder

Existing files stay where they are (`storage/app/public/images`, `storage/app/public/files`), so old `/storage/images/...` URLs keep working; CKFinder's `_thumbs` folders are hidden. See [docs/migrate-from-ckfinder.md](docs/migrate-from-ckfinder.md) for the exact file-by-file change.

### Security

- Every path is normalised and `realpath`-confined to its resource folder; `..`, absolute paths, drive letters, backslashes, control characters, dot segments and links that resolve outside are refused. Copy and delete never follow links.
- Upload types are an allow-list per resource; `php`, `phtml`, `phar`, `htaccess`, `html`, `js`, `svg` and similar are blocked even if a config lists them.
- Content is sniffed (`finfo`) and must match the extension. Images must decode with GD and are re-encoded, which drops EXIF, comments and appended payloads; images over 40 megapixels are refused.
- Names are slugged (`shell.php.jpg` becomes `shell-php.jpg`); renames keep the original extension.
- SVG is off by default; with `allow_svg` it is rewritten by an allow-list sanitiser (no script, event handlers, foreignObject, external references, DTDs).
- Routes use the `web` group (session + CSRF) plus your auth middleware, an optional gate/closure and per-folder rules, and rate limits. The quick-upload route checks Laravel's token or CKEditor 4's double-submit token.
- Chunked uploads are assembled outside the public disk, bound to the user and folder, size-checked and fully re-checked at the end.

### Testing

```bash
composer install && composer test     # PHPUnit + Orchestra Testbench (package)
cd ui && npm install && npm test      # Vitest (UI, picker, chunking, Tiptap)
cd ui && npm run build                # rebuilds dist/
```

### Screenshots

| Light | Dark |
|---|---|
| ![Light](docs/screenshot-light.png) | ![Dark](docs/screenshot-dark.png) |

### License

MIT. See [LICENSE.md](LICENSE.md). Version history: [CHANGELOG.md](CHANGELOG.md).
