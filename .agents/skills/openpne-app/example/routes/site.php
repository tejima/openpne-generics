<?php

use App\Site\Lend\LendController;
use Illuminate\Support\Facades\Route;

// かしかり（App\Site\Lend、/lend）。ログインしたメンバーだけ
Route::middleware(['auth', 'auth.session'])->prefix('lend')->controller(LendController::class)->group(function () {
    Route::get('/', 'index')->name('site.lend.index');
    Route::post('/', 'store')->middleware('throttle:posting')->name('site.lend.store');
    Route::get('/{item}', 'show')->whereNumber('item')->name('site.lend.show');
    Route::post('/{item}', 'save')->whereNumber('item')->middleware('throttle:posting')->name('site.lend.save');
    Route::post('/{item}/delete', 'destroy')->whereNumber('item')->name('site.lend.delete');
    Route::post('/{item}/ask', 'ask')->whereNumber('item')->middleware('throttle:posting')->name('site.lend.ask');
    Route::post('/{item}/lend', 'lend')->whereNumber('item')->name('site.lend.lend');
    Route::post('/{item}/returned', 'returned')->whereNumber('item')->name('site.lend.returned');
    Route::get('/{item}/photo/{name}', 'photo')->whereNumber('item')->where('name', '[A-Za-z0-9]+')->name('site.lend.photo');
});
