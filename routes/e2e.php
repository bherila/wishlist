<?php

use App\Http\Controllers\E2eLoginController;
use Illuminate\Support\Facades\Route;

// Test-only sign-in for the Playwright suite. Required from routes/web.php only when
// App\Support\E2eLogin::enabled() (APP_ENV=testing and E2E_LOGIN_ENABLED=true).
Route::get('/__e2e/login/{email}', E2eLoginController::class)->name('e2e.login');
