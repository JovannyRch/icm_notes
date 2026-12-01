<?php

namespace Tests\Feature;

use App\Models\ServicePayment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelegramBillingBotTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secreto-de-prueba';

    private const CHAT = 111;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-11-20 18:00:00');
        config([
            'billing.start_month' => '2026-09',
            'billing.due_day' => 7,
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.allowed_chat_ids' => [(string) self::CHAT],
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function send(string $text, int $chat = self::CHAT, ?string $secret = self::SECRET)
    {
        return $this->postJson(
            '/api/telegram/webhook',
            ['update_id' => 1, 'message' => ['message_id' => 1, 'chat' => ['id' => $chat], 'text' => $text]],
            $secret === null ? [] : ['X-Telegram-Bot-Api-Secret-Token' => $secret]
        );
    }

    public function test_rejects_requests_without_the_secret(): void
    {
        $this->send('/pago', secret: null)->assertNotFound();
        $this->send('/pago', secret: 'otro')->assertNotFound();

        config(['services.telegram.webhook_secret' => null]);
        $this->send('/pago', secret: '')->assertNotFound();

        $this->assertSame(0, ServicePayment::count());
    }

    public function test_ignores_chats_that_are_not_allowed_except_start(): void
    {
        $this->send('/pago', chat: 999)->assertOk()->assertExactJson([]);
        $this->assertSame(0, ServicePayment::count());

        $this->send('/start', chat: 999)->assertOk()
            ->assertJsonPath('method', 'sendMessage')
            ->assertJsonPath('chat_id', 999)
            ->assertJson(fn ($json) => $json->where('text', fn ($t) => str_contains($t, '999'))->etc());
    }

    public function test_pago_registers_the_first_unpaid_month_with_the_last_amount(): void
    {
        ServicePayment::create(['period' => '2026-09', 'paid_at' => '2026-09-03', 'amount' => 1500]);

        $response = $this->send('/pago')->assertOk()->assertJsonPath('chat_id', self::CHAT);

        $payment = ServicePayment::where('period', '2026-10')->firstOrFail();
        $this->assertSame('2026-11-20', $payment->paid_at->toDateString());
        $this->assertSame('1500.00', $payment->amount);
        $this->assertSame('Registrado desde Telegram', $payment->notes);
        $this->assertStringContainsString('el mismo de 2026-09', $response->json('text'));
        $this->assertStringContainsString('2026-11', $response->json('text')); // sigue pendiente noviembre
    }

    public function test_pago_with_month_amount_date_and_note_in_any_order(): void
    {
        $this->send('/pago@IcmBot transferencia BBVA $1,800 2026-11-05 2026-11')->assertOk();

        $payment = ServicePayment::where('period', '2026-11')->firstOrFail();
        $this->assertSame('2026-11-05', $payment->paid_at->toDateString());
        $this->assertSame('1800.00', $payment->amount);
        $this->assertSame('transferencia BBVA', $payment->notes);
    }

    public function test_pago_goes_to_next_month_when_up_to_date(): void
    {
        foreach (['2026-09', '2026-10', '2026-11'] as $period) {
            ServicePayment::create(['period' => $period, 'paid_at' => "{$period}-01"]);
        }

        $this->send('/pago 1500')->assertOk();

        $this->assertTrue(ServicePayment::where('period', '2026-12')->exists());
    }

    public function test_pago_does_not_overwrite_a_paid_month(): void
    {
        ServicePayment::create(['period' => '2026-10', 'paid_at' => '2026-10-02', 'amount' => 1500]);

        $text = $this->send('/pago 2026-10 2000')->assertOk()->json('text');

        $this->assertStringContainsString('/borrar 2026-10', $text);
        $this->assertSame('1500.00', ServicePayment::where('period', '2026-10')->value('amount'));
    }

    public function test_pago_rejects_invalid_month_and_date(): void
    {
        $this->assertStringContainsString('no es válido', $this->send('/pago 2026-13')->json('text'));
        $this->assertStringContainsString('no es válida', $this->send('/pago 2026-02-30')->json('text'));
        $this->assertSame(0, ServicePayment::count());
    }

    public function test_borrar_estado_and_pagos(): void
    {
        ServicePayment::create(['period' => '2026-09', 'paid_at' => '2026-09-03', 'amount' => 1500]);
        ServicePayment::create(['period' => '2026-10', 'paid_at' => '2026-10-03', 'amount' => 1500]);

        $this->assertStringContainsString('Atrasado: 2026-11', $this->send('/estado')->json('text'));
        $this->assertStringContainsString('2026-10: pagado el 2026-10-03, $1,500.00', $this->send('/pagos')->json('text'));

        $this->send('/borrar 2026-10')->assertOk();
        $this->assertFalse(ServicePayment::where('period', '2026-10')->exists());
        $this->assertStringContainsString('No hay pago', $this->send('/borrar 2026-10')->json('text'));
    }

    public function test_unknown_text_shows_help(): void
    {
        $this->assertStringContainsString('/estado', $this->send('hola')->json('text'));
    }
}
