<?php

use App\Http\Controllers\BankController;
use Illuminate\Support\Facades\Route;

Route::get('/meta', [BankController::class, 'meta']);
Route::get('/index', [BankController::class, 'index']);
Route::post('/questions', [BankController::class, 'questions']);
Route::post('/answer', [BankController::class, 'answer']);
Route::match(['get', 'post'], '/browse', [BankController::class, 'browse']);
Route::get('/question/{id}', [BankController::class, 'detail']);
