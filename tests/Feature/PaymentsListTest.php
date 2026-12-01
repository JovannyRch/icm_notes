<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Note;
use App\Models\NotePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * /pagos: cada note_payments por su cuenta (no agrupado por nota), para cuadrar contra
 * el banco. El cliente pidió explícitamente poder ver todos los pagos con transferencia
 * y tarjeta "para poder rastrearlos más rápido".
 */
class PaymentsListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Branch $branch;

    private Branch $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->branch = Branch::create(['name' => 'A']);
        $this->otherBranch = Branch::create(['name' => 'B']);
    }

    private function note(Branch $branch, string $folio = '1'): Note
    {
        return Note::create([
            'folio' => $folio, 'date' => '2026-11-10', 'branch_id' => $branch->id,
            'purchase_total' => 0, 'sale_total' => 500, 'status' => 'paid', 'purchase_status' => 'paid',
            'delivery_status' => 'entregado_a_cliente', 'flete' => 0,
        ]);
    }

    private function payment(Note $note, array $overrides = []): NotePayment
    {
        return NotePayment::create(array_merge([
            'note_id' => $note->id, 'branch_id' => $note->branch_id, 'date' => $note->date,
            'cash' => 0, 'card' => 0, 'transfer' => 0,
        ], $overrides));
    }

    public function test_lists_only_this_branch_payments_with_totals_over_the_whole_period(): void
    {
        $n = $this->note($this->branch);
        $this->payment($n, ['cash' => 100]);
        $this->payment($n, ['card' => 200, 'card_type' => 'credito']);
        $this->payment($n, ['transfer' => 300]);
        // Otra sucursal: no debe contar ni aparecer.
        $other = $this->note($this->otherBranch);
        $this->payment($other, ['transfer' => 9999]);

        $this->actingAs($this->user)->withSession(['branch_id' => $this->branch->id])
            ->get('/pagos?date=ALL_TIME')
            ->assertInertia(fn ($page) => $page->component('Payments/Index')
                ->where('totals.count', 3)
                ->where('totals.cash', 100)
                ->where('totals.card', 200)
                ->where('totals.transfer', 300)
                ->has('pagination.data', 3));
    }

    public function test_method_filter_only_returns_payments_of_that_method(): void
    {
        $n = $this->note($this->branch);
        $this->payment($n, ['cash' => 100]);
        $this->payment($n, ['card' => 200]);
        $this->payment($n, ['transfer' => 300]);

        $this->actingAs($this->user)->withSession(['branch_id' => $this->branch->id])
            ->get('/pagos?date=ALL_TIME&method=transfer')
            ->assertInertia(fn ($page) => $page->where('method', 'transfer')
                ->has('pagination.data', 1)
                ->where('pagination.data.0.transfer', 300));
    }

    public function test_card_type_filter_narrows_within_card_payments(): void
    {
        $n = $this->note($this->branch);
        $this->payment($n, ['card' => 150, 'card_type' => 'credito']);
        $this->payment($n, ['card' => 250, 'card_type' => 'debito']);

        $this->actingAs($this->user)->withSession(['branch_id' => $this->branch->id])
            ->get('/pagos?date=ALL_TIME&method=card&card_type=debito')
            ->assertInertia(fn ($page) => $page->has('pagination.data', 1)
                ->where('pagination.data.0.card', 250)
                ->where('pagination.data.0.card_type', 'debito'));
    }

    public function test_date_range_filters_payments_by_their_own_date(): void
    {
        $n = $this->note($this->branch);
        $this->payment($n, ['cash' => 100, 'date' => '2026-11-10']);
        // Abono de hoy sobre una nota vieja: el pago cuenta en la fecha en que se hizo.
        $this->payment($n, ['transfer' => 50, 'date' => '2026-12-01']);

        $this->actingAs($this->user)->withSession(['branch_id' => $this->branch->id])
            ->get('/pagos?date=CUSTOM&desde=2026-12-01&hasta=2026-12-01')
            ->assertInertia(fn ($page) => $page->has('pagination.data', 1)
                ->where('pagination.data.0.transfer', 50));
    }

    public function test_cashier_without_notes_view_cannot_see_payments(): void
    {
        $cashier = User::factory()->create();
        $cashier->forceFill(['role' => User::CASHIER])->save();
        $cashier->branches()->sync([$this->branch->id]);

        $this->actingAs($cashier)->withSession(['branch_id' => $this->branch->id])
            ->get('/pagos')->assertForbidden();
    }
}
