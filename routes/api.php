<?php

/*
| Las rutas /api/... de la app viven en routes/web.php: necesitan la sesión (usuario,
| sucursal activa) y su permiso. Antes estaban aquí sin autenticación.
|
| La excepción es el webhook de Telegram: no tiene sesión, lo autentica el secreto
| que Telegram manda en un header (TelegramWebhookController).
*/

use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->middleware('throttle:60,1')
    ->name('telegram.webhook');
