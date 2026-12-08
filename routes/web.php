<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;

Route::get('/', fn () => view('welcome'));


Route::get('test',function(){
    Artisan::call('migrate:fresh');
    // Artisan::call('storage:link');
});