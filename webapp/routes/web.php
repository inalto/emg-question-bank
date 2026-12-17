<?php

use App\Http\Controllers\BankController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app');
Route::get('/media/{path}', [BankController::class, 'media'])->where('path', '.*');
