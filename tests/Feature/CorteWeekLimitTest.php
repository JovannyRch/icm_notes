<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Corte;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sin cortes.history el cajero sólo ve y hace los cortes de la semana en curso (lunes a domingo). */
class CorteWeekLimitTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    protected function setUp(): void
    {
        parent::setUp();
        // Jueves 3 de diciembre de 2026 en México: la semana va del lunes 30 de nov al domingo 6 de dic.
        $this->travelTo(now()->setTimezone('UTC')->setDate(2026, 12, 4)->setTime(3, 0)); // 21:00 del 3 en México
        $this->a = Branch::create(['name' => 'A']);
    }

    private function user(string $role, array $permissions = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'permissions' => $permissions ?: null])->save();
        $user->branches()->sync([$this->a->id]);

        return $user;
    }

    private function corte(string $date, float $sale = 100): Corte
    {
        return Corte::create(['date' => $date, 'sale_total' => $sale, 'notes_total' => $sale, 'cash_total' => $sale, 'card_total' => 0,
            'transfer_total' => 0, 'previous_notes_total' => 0, 'expenses_total' => 0, 'expenses' => [], 'notes' => [], 'returns' => [],
            'previous_notes' => [], 'branch_id' => $this->a->id]);
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession(['branch_id' => $this->a->id]);
    }

    public function test_cashier_list_only_has_the_current_week_whatever_the_filter(): void
    {
        $this->corte('2026-11-29', 5000); // domingo de la semana pasada
        $this->corte('2026-11-30', 100);  // lunes
        $this->corte('2026-12-03', 200);  // hoy
        $this->corte('2026-01-15', 9999);

        foreach (['/cortes', '/cortes?filter=ALL_TIME', '/cortes?filter=LAST_MONTH'] as $uri) {
            $this->as($this->user(User::CASHIER))->get($uri)->assertInertia(fn ($page) => $page
                ->where('filter', 'THIS_WEEK')
                ->where('weekOnly', true)
                ->where('totals.count', 2)
                ->where('totals.sale', 300));
        }
    }

    public function test_cashier_cannot_open_download_or_make_cortes_of_other_weeks(): void
    {
        $cashier = $this->user(User::CASHIER);
        $old = $this->corte('2026-11-29');
        $current = $this->corte('2026-11-30');

        $this->as($cashier)->get(route('cortes.show', $old))->assertForbidden();
        $this->as($cashier)->get(route('cortes.export', $old))->assertForbidden();
        $this->as($cashier)->get('/cortes/crear?date=2026-11-29')->assertForbidden();
        $this->as($cashier)->getJson("/api/notes/{$this->a->id}/2026-11-29")->assertForbidden();
        $this->as($cashier)->post('/cortes', ['date' => '2026-11-29', 'sale_total' => 0, 'notes_total' => 0, 'cash_total' => 0, 'card_total' => 0,
            'transfer_total' => 0, 'previous_notes_total' => 0, 'expenses_total' => 0, 'expenses' => '[]', 'notes' => '[]', 'returns' => '[]',
            'previous_notes' => '[]', 'branch_id' => $this->a->id])->assertForbidden();
        $this->assertSame(2, Corte::count());

        $this->as($cashier)->get(route('cortes.show', $current))->assertOk();
        $this->as($cashier)->getJson("/api/notes/{$this->a->id}/2026-12-06")->assertOk();
        $this->as($cashier)->get('/cortes/crear?date=2026-12-01')->assertInertia(fn ($page) => $page
            ->where('minDate', '2026-11-30')
            ->where('maxDate', '2026-12-06'));
    }

    public function test_owner_and_cashier_with_history_see_every_week(): void
    {
        $old = $this->corte('2026-01-15');

        foreach ([$this->user(User::OWNER), $this->user(User::CASHIER, ['cortes.history' => true])] as $user) {
            $this->as($user)->get(route('cortes.show', $old))->assertOk();
            $this->as($user)->get('/cortes?filter=ALL_TIME')->assertInertia(fn ($page) => $page
                ->where('weekOnly', false)
                ->where('totals.count', 1));
            $this->as($user)->get('/cortes/crear?date=2026-01-15')->assertInertia(fn ($page) => $page
                ->where('minDate', null)
                ->where('maxDate', null));
        }
    }

    public function test_owner_can_filter_this_week(): void
    {
        $this->corte('2026-11-29', 5000);
        $this->corte('2026-12-06', 70);

        $this->as($this->user(User::OWNER))->get('/cortes?filter=THIS_WEEK')->assertInertia(fn ($page) => $page
            ->where('totals.count', 1)
            ->where('totals.sale', 70));
    }
}
