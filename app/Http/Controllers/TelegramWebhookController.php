<?php

namespace App\Http\Controllers;

use App\Services\BillingBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook del bot de Telegram para registrar los pagos mensuales del sistema.
 * No usa sesión: Telegram manda el secreto de TELEGRAM_WEBHOOK_SECRET en un header,
 * y sólo se atiende a los chats de TELEGRAM_ALLOWED_CHAT_IDS. La respuesta va en el
 * mismo webhook (method sendMessage), así que no hace falta llamar a la API de Telegram.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, BillingBotService $bot): JsonResponse
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_if($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 404);

        $message = $request->input('message');
        $chatId = data_get($message, 'chat.id');
        $text = data_get($message, 'text');
        if ($chatId === null || ! is_string($text)) {
            return response()->json([]); // ediciones, fotos, etc.: se ignoran
        }

        if (! in_array((string) $chatId, config('services.telegram.allowed_chat_ids'), true)) {
            Log::warning('Telegram: mensaje de un chat no autorizado', ['chat_id' => $chatId]);

            // Sólo /start contesta, para poder dar de alta el chat la primera vez.
            return str_starts_with($text, '/start')
                ? $this->reply($chatId, "Este chat no está autorizado.\nSu id es {$chatId}: agrégalo a TELEGRAM_ALLOWED_CHAT_IDS.")
                : response()->json([]);
        }

        Log::info('Telegram: comando de pagos del servicio', ['chat_id' => $chatId, 'text' => $text]);

        return $this->reply($chatId, $bot->handle($text));
    }

    private function reply($chatId, string $text): JsonResponse
    {
        return response()->json(['method' => 'sendMessage', 'chat_id' => $chatId, 'text' => $text]);
    }
}
