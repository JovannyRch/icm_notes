<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Le dice a Telegram a qué URL mandar los mensajes del bot de pagos, con el secreto
 * que TelegramWebhookController espera. Correrlo una vez por servidor (o al cambiar el dominio).
 */
class SetTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {url? : URL pública del webhook (por defecto, la de APP_URL)}';

    protected $description = 'Registra el webhook del bot de Telegram de pagos del servicio';

    public function handle(): int
    {
        $token = config('services.telegram.bot_token');
        $secret = config('services.telegram.webhook_secret');
        if (! $token || ! $secret) {
            $this->error('Faltan TELEGRAM_BOT_TOKEN y/o TELEGRAM_WEBHOOK_SECRET en el .env.');

            return self::FAILURE;
        }

        // Telegram sólo acepta HTTPS; en la consola route() arma la URL con APP_URL, que puede venir en http.
        $url = preg_replace('#^http://#', 'https://', $this->argument('url') ?: route('telegram.webhook'));
        if (in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
            $this->error("La URL es {$url}: pon el dominio real en APP_URL o pásalo al comando, p. ej. php artisan telegram:webhook https://tu-dominio/api/telegram/webhook");

            return self::FAILURE;
        }

        $response = Http::post("https://api.telegram.org/bot{$token}/setWebhook", [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message'],
        ]);

        if (! $response->json('ok')) {
            $this->error('Telegram respondió: '.($response->json('description') ?? $response->body()));

            return self::FAILURE;
        }

        $this->info("Webhook registrado en {$url}");

        return self::SUCCESS;
    }
}
