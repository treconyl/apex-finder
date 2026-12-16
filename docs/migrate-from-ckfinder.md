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
    { "type": "vcs", "url": "git@github.com:treconyl/apex-finder.git", "no-api": true }
],
"config": {
    "preferred-install": { "treconyl/apex-*": "source", "*": "dist" }
}
```

The repo is private: `no-api` plus `source` makes Composer clone it over Git (your SSH key) instead of downloading a GitHub zipball,
which needs a token and fails with a 404 without one. A Docker container has no SSH key, so run `composer install` on the host, or pass
a real GitHub token as `COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}'` (an empty token breaks every GitHub download).
Removing CKFinder also drops its AWS, Azure, Dropbox and FTP flysystem dependencies (14 packages on laravel-base).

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
`bootstrap/app.php`, so the line was already dead; laravel-base deletes the file). ApexFinder needs no exemption: its JSON calls send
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

## 6. The seven editor views

`Modules/Admin/resources/views/{category,contact,page,post,product,qa,recruitment}/create-edit.blade.php` (product has two editors,
so eight in all). Replace the six `filebrowser*` lines in each `CKEDITOR.replace(...)` with:

```js
filebrowserBrowseUrl: '{{ route('admin.apexfinder.page', ['type' => 'files']) }}',
filebrowserImageBrowseUrl: '{{ route('admin.apexfinder.page', ['type' => 'images']) }}',
filebrowserUploadUrl: '{{ route('admin.apexfinder.quick-upload', ['type' => 'files']) }}',
filebrowserImageUploadUrl: '{{ route('admin.apexfinder.quick-upload', ['type' => 'images']) }}'
```

The `filebrowserFlash*` lines are dropped (Flash is gone). laravel-base's CKEditor 4 build has no `uploadimage` plugin, so paste and
drag-and-drop upload into the editor stay off. If a site's build has it, also add:

```js
uploadUrl: '{{ route('admin.apexfinder.quick-upload', ['type' => 'images', 'responseType' => 'json']) }}',
fileTools_requestHeaders: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
```

## 7. Featured-image inputs (if any)

laravel-base's featured image (`x-admin::form.image`) is a plain file input posted with the form, not CKFinder: leave it as is.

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
use the Upload tab. Update any test that hit `admin.ckfinder_connector` (laravel-base: `AdminAuthorizationTest`).
