<?php

use Illuminate\Support\Facades\Route;
use Treconyl\ApexFinder\Http\FinderController as F;

// The framework CSRF base class (Laravel 13: PreventRequestForgery, 11/12: VerifyCsrfToken); subclasses such as a site's own
// App\Http\Middleware\VerifyCsrfToken are excluded with it.
$csrf = class_exists(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
    ? \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class
    : \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class;

Route::prefix(config('apexfinder.route.prefix', 'apexfinder'))
    ->middleware(config('apexfinder.route.middleware', ['web', 'auth']))
    ->name(config('apexfinder.route.name', 'apexfinder.'))
    ->group(function () use ($csrf) {
        Route::get('/', [F::class, 'page'])->middleware('throttle:apexfinder-read')->name('page');

        Route::prefix('api')->group(function () use ($csrf) {
            Route::middleware('throttle:apexfinder-read')->group(function () {
                Route::get('list', [F::class, 'list'])->name('list');
                Route::get('folders', [F::class, 'folders'])->name('folders');
                Route::get('info', [F::class, 'info'])->name('info');
                Route::get('thumb', [F::class, 'thumb'])->name('thumb');
            });
            Route::middleware('throttle:apexfinder-write')->group(function () use ($csrf) {
                Route::post('folder', [F::class, 'createFolder'])->name('folder');
                Route::post('upload', [F::class, 'upload'])->name('upload');
                Route::post('chunk', [F::class, 'chunk'])->name('chunk');
                // CKEditor 4 form uploads cannot send Laravel's token; the controller checks it, or CKEditor's double-submit cookie.
                Route::post('quick-upload', [F::class, 'quickUpload'])->withoutMiddleware($csrf)->name('quick-upload');
                Route::post('rename', [F::class, 'rename'])->name('rename');
                Route::post('move', [F::class, 'move'])->name('move');
                Route::post('copy', [F::class, 'copy'])->name('copy');
                Route::post('delete', [F::class, 'delete'])->name('delete');
                Route::post('edit', [F::class, 'edit'])->name('edit');
            });
        });
    });
