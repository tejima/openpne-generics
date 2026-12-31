<?php

/*
 * このサイトだけのアプリのルート（App\Site\Apps）。名前は site. で始める。作り方は .agents/skills/openpne-app。
 * OpenPNE Generics の側は、この先このファイルの中身を変えない。
 */

use App\Site\Lunch\LunchController;
use Illuminate\Support\Facades\Route;

// ランチランダマイザー（App\Site\Lunch、章 day4）。ランチのグループに入っている人だけ
Route::middleware(['auth', 'auth.session'])->prefix('lunch')->controller(LunchController::class)->group(function () {
    Route::get('/', 'index')->name('site.lunch.index');
    Route::get('/{day}', 'show')->whereNumber('day')->name('site.lunch.show');
    Route::post('/{day}/answer', 'answer')->whereNumber('day')->middleware('throttle:posting')->name('site.lunch.answer');
});
