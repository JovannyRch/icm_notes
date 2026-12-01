<?php

namespace App\Services;

use App\Models\ServicePayment;
use Carbon\CarbonImmutable;

/**
 * Comandos del bot de Telegram para los pagos mensuales del sistema (service_payments).
 * Recibe el texto del mensaje y devuelve la respuesta; quién puede usarlo lo decide
 * TelegramWebhookController.
 */
class BillingBotService
{
    public const HELP = "Comandos:\n"
        ."/pago — registra el primer mes sin pagar, hoy, con el monto del último pago\n"
        ."/pago 2026-11 1500 2026-11-05 transferencia — mes, monto, fecha de pago y nota (todo opcional, en cualquier orden)\n"
        ."/estado — meses pendientes\n"
        ."/pagos — últimos pagos registrados\n"
        .'/borrar 2026-11 — elimina el pago de ese mes';

    public function __construct(private BillingStatusService $billing) {}

    public function handle(string $text): string
    {
        $words = preg_split('/\s+/', trim($text)) ?: [];
        // En grupos Telegram manda "/pago@NombreDelBot".
        $command = strtolower(explode('@', array_shift($words) ?? '')[0]);

        return match ($command) {
            '/pago' => $this->pay($words),
            '/estado' => $this->status(),
            '/pagos' => $this->recent(),
            '/borrar' => $this->delete($words),
            default => self::HELP,
        };
    }

    private function pay(array $words): string
    {
        $period = null;
        $paidAt = null;
        $amount = null;
        $notes = [];

        foreach ($words as $word) {
            if ($period === null && preg_match('/^\d{4}-\d{2}$/', $word)) {
                $period = $word;
            } elseif ($paidAt === null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $word)) {
                $paidAt = $word;
            } elseif ($amount === null && preg_match('/^\$?\d[\d,]*(\.\d{1,2})?$/', $word)) {
                $amount = (float) str_replace(['$', ','], '', $word);
            } else {
                $notes[] = $word;
            }
        }

        if ($period !== null && ! $this->validMonth($period)) {
            return "El mes {$period} no es válido. Usa AAAA-MM, por ejemplo 2026-11.";
        }
        if ($paidAt !== null && ! $this->validDate($paidAt)) {
            return "La fecha {$paidAt} no es válida. Usa AAAA-MM-DD.";
        }

        $period ??= $this->nextUnpaidPeriod();
        if ($existing = ServicePayment::where('period', $period)->first()) {
            return "{$period} ya estaba registrado (pagado el {$existing->paid_at->toDateString()}".$this->money($existing->amount)
                .").\nSi quieres cambiarlo, primero /borrar {$period}.";
        }

        $last = ServicePayment::whereNotNull('amount')->orderByDesc('period')->first();
        $amountNote = '';
        if ($amount === null && $last) {
            $amount = (float) $last->amount;
            $amountNote = " (el mismo de {$last->period})";
        }

        ServicePayment::create([
            'period' => $period,
            'paid_at' => $paidAt ?? $this->today()->toDateString(),
            'amount' => $amount,
            'notes' => mb_substr(trim(implode(' ', $notes)) ?: 'Registrado desde Telegram', 0, 255),
        ]);

        $payment = ServicePayment::where('period', $period)->first();

        return "✅ Pago de {$period} registrado.\n"
            ."Fecha: {$payment->paid_at->toDateString()}\n"
            .'Monto: '.($amount === null ? 'sin monto' : format_currency($amount).$amountNote)."\n"
            ."Nota: {$payment->notes}\n\n"
            .$this->status();
    }

    private function status(): string
    {
        $status = $this->billing->status($this->today());
        if ($status === null) {
            return 'El recordatorio de pago está apagado (BILLING_START_MONTH vacío).';
        }

        return match ($status['state']) {
            'ok' => '🟢 Al corriente.',
            'due' => "🟡 Pendiente: {$status['pending'][0]} (vence el {$status['due_date']}).",
            default => '🔴 Atrasado: '.implode(', ', $status['pending'])." (vencía el {$status['due_date']}).",
        };
    }

    private function recent(): string
    {
        $payments = ServicePayment::orderByDesc('period')->limit(6)->get();
        if ($payments->isEmpty()) {
            return 'Todavía no hay pagos registrados.';
        }

        return "Últimos pagos:\n".$payments
            ->map(fn (ServicePayment $p) => "• {$p->period}: pagado el {$p->paid_at->toDateString()}".$this->money($p->amount))
            ->implode("\n");
    }

    private function delete(array $words): string
    {
        $period = $words[0] ?? '';
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            return 'Indica el mes a borrar, por ejemplo: /borrar 2026-11';
        }

        $payment = ServicePayment::where('period', $period)->first();
        if (! $payment) {
            return "No hay pago registrado para {$period}.";
        }
        $payment->delete();

        return "🗑 Pago de {$period} eliminado.\n\n".$this->status();
    }

    /** El primer mes sin pagar desde BILLING_START_MONTH (o desde el mes actual), aunque sea a futuro. */
    private function nextUnpaidPeriod(): string
    {
        $current = $this->today()->format('Y-m');
        $start = config('billing.start_month');
        $from = $start && preg_match('/^\d{4}-\d{2}$/', $start) && $start < $current ? $start : $current;

        $paid = ServicePayment::where('period', '>=', $from)->pluck('period')->all();
        $month = CarbonImmutable::createFromFormat('!Y-m', $from);
        while (in_array($month->format('Y-m'), $paid, true)) {
            $month = $month->addMonth();
        }

        return $month->format('Y-m');
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('billing.timezone'));
    }

    private function validMonth(string $period): bool
    {
        [$year, $month] = array_map('intval', explode('-', $period));

        return $month >= 1 && $month <= 12 && $year >= 2000;
    }

    private function validDate(string $date): bool
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year);
    }

    private function money($amount): string
    {
        return $amount === null ? '' : ', '.format_currency($amount);
    }
}
