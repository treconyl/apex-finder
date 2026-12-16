# Migrate laravel-base from CKFinder to ApexFinder

File-by-file guide for `laravel-base` (and sites cloned from it, such as laravel-hsc). Uploaded files do not move:
ApexFinder reads the same `storage/app/public/images` and `storage/app/public/files` folders CKFinder wrote, so every
existing `/storage/images/...` and `/storage/files/...` URL keeps working. CKFinder's `_thumbs` folders are hidden and left alone.

Run the commands inside the app container if the site runs in Docker (`cd .docker && docker compose exec app ...`).

## 1. composer.json

```bash
composer remove ckfinder/ckfinder-laravel-package
```

Then delete the inline `"type": "package"` repository entry for `ckfinder/ckfinder-laravel-package` from `repositories`
(composer remove leaves it), and add the ApexFinder repository:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:treconyl/apex-finder.git" }
]
```

```bash
composer require treconyl/apex-finder
php artisan vendor:publish --tag=apexfinder-config
php artisan vendor:publish --tag=apexfinder-assets
php artisan storage:link        # skip if public/storage already exists
php artisan apexfinder:doctor
```

`laravel-assets` is also a publish tag of ApexFinder, so the default `post-update-cmd` (`vendor:publish --tag=laravel-assets --force`)
refreshes the JS/CSS after every `composer update`.

## 2. config/apexfinder.php

Mount ApexFinder inside the admin area with the admin's own middleware, so the existing permission rule gates it. Ship this in the
same deploy as step 1: until it is set, the routes use the default `['web', 'auth']`, which admits any user of the default guard.

```php
'route' => [
    'prefix' => 'admin/apexfinder',
    'middleware' => ['web', \Modules\Admin\Http\Middleware\AuthenticateAdmin::class, \Modules\Admin\Http\Middleware\AuthorizeAdminPermission::class],
    'name' => 'admin.apexfinder.',
],
```

Everything else keeps its default: disk `public`, folders `images` (from `APEXSEO_MEDIA_PATH`, shared with the Apex SEO Master connector), `videos`, `files`.

## 3. Modules/Admin/routes/web.php

Delete these lines (and the `use CKSource\CKFinderBridge\Controller\CKFinderController;` import):

```php
Route::any('ckfinder/connector', [CKFinderController::class, 'requestAction'])->name('ckfinder_connector');
Route::any('ckfinder/browser', [CKFinderController::class, 'browserAction'])->name('ckfinder_browser');
```

ApexFinder registers its own routes (`admin.apexfinder.page`, `admin.apexfinder.quick-upload`, ...).

## 4. CSRF exemption

In `app/Http/Middleware/VerifyCsrfToken.php` remove `'ckfinder/*'` from `$except` (on laravel-base this class is not registered in
`bootstrap/app.php`, so the line was already dead; delete the file if nothing else uses it). ApexFinder needs no exemption: its JSON calls send
`X-CSRF-TOKEN`, and its quick-upload route checks Laravel's token or CKEditor 4's own double-submit token itself.

## 5. Modules/Admin/config/config.php (permissions)

```php
// Upload / ApexFinder: needs at least one create-* or update-* permission
'upload_routes' => array_merge(
    ['uploads.process', 'uploads.load'],
    array_map(fn ($name) => 'apexfinder.'.$name, \Treconyl\ApexFinder\ApexFinder::routeNames()),
),
```

(`AuthorizeAdminPermission` strips the `admin.` prefix, so the names are `apexfinder.page`, `apexfinder.list`, ...)

## 6. The six editor views

`Modules/Admin/resources/views/{category,page,post,product,qa,recruitment}/create-edit.blade.php` (product has two editors).
Replace the six `filebrowser*` lines in each `CKEDITOR.replace(...)` with:

```js
filebrowserBrowseUrl: '{{ route('admin.apexfinder.page', ['type' => 'files']) }}',
filebrowserImageBrowseUrl: '{{ route('admin.apexfinder.page', ['type' => 'images']) }}',
filebrowserUploadUrl: '{{ route('admin.apexfinder.quick-upload', ['type' => 'files']) }}',
filebrowserImageUploadUrl: '{{ route('admin.apexfinder.quick-upload', ['type' => 'images']) }}',
uploadUrl: '{{ route('admin.apexfinder.quick-upload', ['type' => 'images', 'responseType' => 'json']) }}',
fileTools_requestHeaders: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
```

The `filebrowserFlash*` lines are dropped (Flash is gone). `uploadUrl` makes paste and drag-and-drop of images work when the
`uploadimage` plugin is loaded.

## 7. Featured-image inputs (if any)

A view that used `CKFinder.popup(...)` / `selectActionFunction` for an image field uses the popup helper instead:

```html
<script src="{{ asset('vendor/apexfinder/apexfinder-popup.js') }}"></script>
<script>
    document.querySelector('#pick-thumbnail').addEventListener('click', () => ApexFinder.popup({
        url: '{{ route('admin.apexfinder.page') }}',
        resource: 'images',
        onSelect: (files) => { document.querySelector('#thumbnail').value = files[0].url; },
    }));
</script>
```

## 8. Delete CKFinder leftovers

```bash
rm -rf public/assets/libs/ckfinder resources/views/vendor/ckfinder
rm config/ckfinder.php app/Http/Middleware/CustomCKFinderAuth.php
```

Remove `CKFINDER_LICENSE_NAME` and `CKFINDER_LICENSE_KEY` from `.env.example` (and `.env`), and any `CustomCKFinderAuth` registration
(`bootstrap/app.php` or a route group). Keep `public/assets/libs/ckeditor` (CKEditor 4 itself stays).

## 9. Check

```bash
php artisan route:list --name=apexfinder
php artisan apexfinder:doctor
php artisan test
```

Then in the admin: open a post, click the image button -> Browse server -> ApexFinder opens; pick an image -> it is inserted;
use the Upload tab; paste an image into the editor.
