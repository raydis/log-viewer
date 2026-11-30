<?php

use Illuminate\Support\Facades\Route;
use Raydis\LogViewer\Http\Controllers\RaydisLogViewerController;

$enabled = config('raydis-log-viewer.enabled', config('raytech-log-viewer.enabled', true));

if ($enabled) {
    $prefix = config('raydis-log-viewer.route.prefix', config('raytech-log-viewer.route.prefix', 'log-viewer'));
    $domain = config('raydis-log-viewer.route.domain', config('raytech-log-viewer.route.domain', null));
    $namePrefix = config('raydis-log-viewer.route.name', config('raytech-log-viewer.route.name', 'log-viewer.'));

    $routeGroup = Route::prefix($prefix)->name($namePrefix);

    if (!empty($domain)) {
        $routeGroup->domain($domain);
    }

    $routeGroup->group(function () {
        Route::get('/', [RaydisLogViewerController::class, 'index'])->name('index');
        Route::post('/auth', [RaydisLogViewerController::class, 'authenticate'])->name('auth');
        Route::post('/logout', [RaydisLogViewerController::class, 'logout'])->name('logout');
        Route::post('/clear', [RaydisLogViewerController::class, 'clear'])->name('clear');
        Route::get('/download', [RaydisLogViewerController::class, 'download'])->name('download');
        Route::get('/raw', [RaydisLogViewerController::class, 'raw'])->name('raw');
        Route::get('/assets/{file}', [RaydisLogViewerController::class, 'asset'])->where('file', '.*')->name('asset');
    });
}
