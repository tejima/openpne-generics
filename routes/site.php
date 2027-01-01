<?php

/*
 * このサイトだけのアプリのルート（App\Site\Apps）。名前は site. で始める。作り方は .agents/skills/openpne-app。
 * OpenPNE Generics の側は、この先このファイルの中身を変えない。
 */

use App\Site\Seats\SeatController;
use Illuminate\Support\Facades\Route;

// 座席表（App\Site\Seats、章 day5）。その教室のグループに入っている人だけ
Route::middleware(['auth', 'auth.session'])->prefix('seats')->controller(SeatController::class)->group(function () {
    Route::get('/', 'index')->name('site.seats.index');
    Route::post('/', 'store')->middleware('throttle:posting')->name('site.seats.store');
    Route::get('/{room}', 'show')->whereNumber('room')->name('site.seats.show');
    Route::post('/{room}/names', 'names')->whereNumber('room')->middleware('throttle:posting')->name('site.seats.names');
    Route::post('/seat/{seat}', 'rename')->whereNumber('seat')->middleware('throttle:posting')->name('site.seats.rename');
    Route::post('/seat/{seat}/delete', 'destroy')->whereNumber('seat')->middleware('throttle:posting')->name('site.seats.delete');
    Route::post('/seat/{seat}/sit', 'sit')->whereNumber('seat')->middleware('throttle:posting')->name('site.seats.sit');
    Route::post('/seat/{seat}/leave', 'leave')->whereNumber('seat')->middleware('throttle:posting')->name('site.seats.leave');
    Route::post('/seat/{seat}/know', 'know')->whereNumber('seat')->middleware('throttle:posting')->name('site.seats.know');
});
