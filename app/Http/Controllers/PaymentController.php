<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FiltersByDateRange;
use App\Models\NotePayment;
use Inertia\Inertia;

/**
 * Pagos: cada evento de pago (note_payments) de la sucursal activa, uno por fila —
 * a diferencia de Notas, donde una sola nota puede mezclar efectivo, tarjeta y
 * transferencia en varias filas. Pensada para cuadrar rápido contra el banco:
 * filtra por método y por rango de fechas, mismo patrón de "totales + paginado"
 * que NoteController::index().
 */
class PaymentController extends Controller
{
    use FiltersByDateRange;

    private const METHODS = ['cash', 'card', 'transfer'];

    public function index()
    {
        $branchId = currentBranchId();
        $date = request('date') ?? 'THIS_WEEK';
        $method = in_array(request('method'), self::METHODS, true) ? request('method') : null;
        $cardType = in_array(request('card_type'), NotePayment::CARD_TYPES, true) ? request('card_type') : null;

        $filtered = NotePayment::query()
            ->where('branch_id', $branchId)
            ->when($this->dateRange($date), fn ($q, $between) => $q->whereBetween('date', $between))
            ->when($method, fn ($q) => $q->where($method, '>', 0.009))
            ->when($cardType, fn ($q) => $q->where('card_type', $cardType));

        // Totales de TODO el periodo filtrado (no sólo de la página).
        $totals = (clone $filtered)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(cash), 0) as cash, COALESCE(SUM(card), 0) as card, COALESCE(SUM(transfer), 0) as transfer')
            ->first();

        $payments = $filtered
            ->with('note:id,folio,customer')
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50)
            ->appends(request()->query());

        $f = fn ($v) => round((float) $v, 2);

        return Inertia::render('Payments/Index', [
            'pagination' => $payments->through(fn (NotePayment $p) => [
                'id' => $p->id,
                'note_id' => $p->note_id,
                'folio' => $p->note?->folio,
                'customer' => $p->note?->customer,
                // Igual que en CajaController::sales(): el cast "date" trae hora, se trunca.
                'date' => substr((string) $p->date, 0, 10),
                'cash' => $f($p->cash),
                'card' => $f($p->card),
                'card_type' => $p->card_type,
                'transfer' => $f($p->transfer),
                'description' => $p->description,
            ]),
            'date' => $date,
            'dateRange' => $this->dateRange($date),
            'method' => $method,
            'card_type' => $cardType,
            'totals' => [
                'count' => (int) $totals->count,
                'cash' => $f($totals->cash),
                'card' => $f($totals->card),
                'transfer' => $f($totals->transfer),
            ],
        ]);
    }
}
