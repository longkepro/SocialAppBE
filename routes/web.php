<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function () {
    return ['Laravel' => app()->version()];
});

Route::get('/docs', function () {
    return redirect('/swagger/index.html');
});

Route::get('/swagger', function () {
    return redirect('/swagger/index.html');
});

Route::get('/captcha/turnstile-mobile', function () {
    return view('captcha.turnstile', [
        'siteKey' => config('services.turnstile.site_key', ''),
    ]);
});




