<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;

// メールアドレス確認（signup 後に送信される確認メール内のリンクから呼ばれる）
Route::get('/verify', [AuthController::class, 'verify']);

// @ANCHOR-20261201-PASSWORD-RESET  パスワードを決め直す画面（パスワードの決め直しのメール内のリンクから開く）
Route::get('/reset-password', [AuthController::class, 'resetPasswordForm']);

Route::get('/', function () {
    return view('welcome');
});
