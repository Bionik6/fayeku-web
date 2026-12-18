<?php

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\Sme\RegisterController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/auth')->group(function () {
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register')->name('api.auth.register');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login-ip')->name('api.auth.login');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->middleware('throttle:password-reset-link')->name('api.auth.forgot-password');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:auth-token')->name('api.auth.reset-password');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/verify-email', [EmailVerificationController::class, 'verify'])->middleware('throttle:otp-verify')->name('api.auth.verify-email');
        Route::post('/verify-email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:otp-resend')->name('api.auth.verify-email.resend');
        Route::post('/logout', [LogoutController::class, 'destroy'])->name('api.auth.logout');
    });
});
