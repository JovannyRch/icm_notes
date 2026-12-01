<?php

use App\Http\Controllers\BranchController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CorteController;
use App\Http\Controllers\CorteSemanalController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HeldSaleController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ServicePaymentController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockEntryController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\UsageController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Cada ruta va en el bloque del permiso que la protege (config/permissions.php).
| tests/Feature/RouteAuthorizationTest.php falla si una ruta queda sin auth o sin
| permiso: al agregar una ruta, ponla en su bloque.
*/

Route::get('/', fn () => redirect()->route('dashboard'));

Route::middleware(['auth', 'verified'])->group(function () {

    // Pantalla inicial: quien no tiene dashboard (cajero) se va a su pantalla (ver controlador).
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Cambiar de sucursal: sólo a una de las asignadas al usuario.
    Route::post('/set-branch', function (Request $request) {
        $request->validate(['branch_id' => 'required|exists:branches,id']);
        abort_unless($request->user()->canAccessBranch((int) $request->branch_id), 403, 'No tienes acceso a esa sucursal.');
        session()->put('branch_id', (int) $request->branch_id);
        session()->save();

        return response()->json(['message' => 'Branch set successfully'], 200);
    })->name('set-branch');

    Route::get('/api/branches', [BranchController::class, 'getList']);

    // Destino del QR del ticket (/v/CODIGO): sólo con sesión; el controlador decide a dónde
    // mandar según el usuario y si la venta es de una sucursal suya.
    Route::get('/v/{code}', [TicketController::class, 'verify'])->name('notes.verify')->where('code', '[A-Za-z0-9]{10}');

    // Volver a la cuenta del super_admin tras "entrar como" (el controlador valida la sesión).
    Route::post('/admin/volver-a-mi-cuenta', [ImpersonationController::class, 'stop'])->name('impersonation.stop');

    // --- Caja ---------------------------------------------------------------
    Route::middleware('can:sales.create')->group(function () {
        Route::get('/caja', [CajaController::class, 'index'])->name('caja');
        Route::post('/caja/ventas', [CajaController::class, 'store'])->name('caja.store');
        // Cancelar: el controlador exige sales.cancel_own, que sea suya y del día.
        Route::post('/caja/ventas/{note}/cancelar', [CajaController::class, 'cancel'])->name('caja.cancel');
        // Poner en espera: aparcar una venta a medio armar (por sucursal, no por cajero) y recuperarla después.
        Route::get('/api/held-sales', [HeldSaleController::class, 'index']);
        Route::post('/api/held-sales', [HeldSaleController::class, 'store']);
        Route::delete('/api/held-sales/{heldSale}', [HeldSaleController::class, 'destroy']);
    });

    // --- Catálogo de consulta (mostrador): sin costos ----------------------------
    Route::middleware('can:products.view')->group(function () {
        Route::get('/catalogo', [CatalogController::class, 'index'])->name('catalog');
    });

    // --- Ticket (80 mm) ----------------------------------------------------------
    Route::middleware('can:tickets.view')->group(function () {
        Route::get('/nota/{note}/ticket', [TicketController::class, 'show'])->name('tickets.show');
        Route::get('/nota/{note}/ticket/pdf', [TicketController::class, 'pdf'])->name('tickets.pdf');
    });

    // --- Sucursales y datos del ticket ---------------------------------------------
    Route::middleware('can:branches.manage')->group(function () {
        Route::get('/sucursales', [BranchController::class, 'index'])->name('branches.index');
        Route::put('/sucursales/{branch}/ticket', [BranchController::class, 'updateTicket'])->name('branches.ticket.update');
        Route::put('/sucursales/{branch}/corte-semanal', [BranchController::class, 'updateWeekly'])->name('branches.weekly.update');
        Route::get('/sucursales/{branch}/ticket-prueba', [TicketController::class, 'sample'])->name('branches.ticket.sample');
    });

    Route::middleware('can:sales.history')->group(function () {
        Route::get('/caja/ventas', [CajaController::class, 'sales'])->name('caja.sales');
    });

    // --- Dashboard -----------------------------------------------------------
    Route::middleware('can:dashboard.view')->group(function () {
        Route::get('/dashboard/exportar', [DashboardController::class, 'export'])->name('dashboard.export');
    });

    // --- Notas de venta ------------------------------------------------------
    Route::middleware('can:notes.view')->group(function () {
        Route::get('/notas', [NoteController::class, 'index'])->name('notas');
        Route::get('/api/notes/status/pending', [NoteController::class, 'getPendingNotes']);
        // Pagos: cada abono/pago por su cuenta (no por nota), para cuadrar contra el banco.
        Route::get('/pagos', [PaymentController::class, 'index'])->name('payments.index');
    });

    Route::middleware('can:notes.manage')->group(function () {
        Route::get('/nota/crear', [NoteController::class, 'create'])->name('notes.create');
        Route::post('/nota', [NoteController::class, 'store'])->name('notes.store');
        Route::get('/nota/{note}', [NoteController::class, 'show'])->name('notes.show');
        Route::put('/nota/{note}', [NoteController::class, 'update'])->name('notes.update');
        Route::post('/nota/{note}/destroy', [NoteController::class, 'destroy'])->name('notes.destroy');
        Route::post('/nota/destroyItems', [NoteController::class, 'deleteNotes'])->name('notes.destroy.items');
        Route::patch('/nota/{note}/archive', [NoteController::class, 'switchArchive'])->name('notes.archive');
        Route::post('/nota/{note}/cobrar', [NoteController::class, 'collect'])->name('notes.collect');
        Route::post('/branch/archive', [NoteController::class, 'archiveNotes'])->name('notes.archive.items');
        Route::post('/branch/unarchive', [NoteController::class, 'unarchiveNotes'])->name('notes.unarchive.items');
    });

    // --- Búsqueda de productos, existencias y clientes conocidos (notas, caja, notas de entrada) ---
    Route::middleware('can:products.search')->group(function () {
        Route::get('/api/products/search', [ProductController::class, 'search']);
        Route::get('/api/products/stock', [ProductController::class, 'stockByIds']);
        Route::get('/api/customers/search', [CustomerController::class, 'search']);
    });

    // --- Productos ------------------------------------------------------------
    Route::middleware('can:products.manage')->group(function () {
        Route::get('/productos', [ProductController::class, 'index'])->name('products');
        Route::get('/productos/crear', [ProductController::class, 'create'])->name('products.create');
        Route::post('/productos', [ProductController::class, 'store'])->name('products.store');
        // Ajuste masivo de precio o costo (selección o marca).
        Route::post('/productos/ajustar-precios', [ProductController::class, 'bulkPrice'])->name('products.bulk-price');
        Route::get('/productos/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::put('/productos/{product}', [ProductController::class, 'update'])->name('products.update');
        // Edición rápida desde la lista (precio, costo, IVA, extra, existencias).
        Route::patch('/productos/{product}/rapido', [ProductController::class, 'quickUpdate'])->name('products.quick-update');
        Route::delete('/productos/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        Route::post('/productos/destroy/items', [ProductController::class, 'destroyItems'])->name('products.destroy.items');
        Route::post('/productos/destroy/all', [ProductController::class, 'destroyAll'])->name('products.destroy.all');
        // Importa/exporta catálogo y existencias de la sucursal activa.
        Route::post('/import-products', [ProductImportController::class, 'store'])->name('import.products');
        Route::get('/export-products', [ProductImportController::class, 'export'])->name('export.products');
    });

    // --- Inventario -----------------------------------------------------------
    Route::middleware('can:stock.manage')->group(function () {
        Route::resource('stock', StockController::class)->only(['index', 'store'])->names([
            'index' => 'stock.index',
            'store' => 'stock.store',
        ]);
        Route::post('/stock-movements', [StockMovementController::class, 'store'])->name('stock-movements.store');
        Route::get('/notas-entrada', [StockEntryController::class, 'index'])->name('stock-entries.index');
        Route::get('/nota-entrada/crear', [StockEntryController::class, 'create'])->name('stock-entries.create');
        Route::post('/nota-entrada', [StockEntryController::class, 'store'])->name('stock-entries.store');
        Route::get('/nota-entrada/{entry}', [StockEntryController::class, 'show'])->whereNumber('entry')->name('stock-entries.show');
        Route::patch('/nota-entrada/{entry}/estado', [StockEntryController::class, 'updateStatus'])->whereNumber('entry')->name('stock-entries.status');
        Route::get('/nota-entrada/{entry}/editar', [StockEntryController::class, 'edit'])->whereNumber('entry')->name('stock-entries.edit');
        Route::put('/nota-entrada/{entry}', [StockEntryController::class, 'update'])->whereNumber('entry')->name('stock-entries.update');
        Route::delete('/nota-entrada/{entry}', [StockEntryController::class, 'destroy'])->whereNumber('entry')->name('stock-entries.destroy');
        Route::put('/sucursales/{branch}/extra', [BranchController::class, 'updateExtra'])->name('branches.extra.update');
    });

    // --- Cortes del día (también el cajero, en su sucursal y sin ver compras) ----
    Route::middleware('can:cortes.create')->group(function () {
        Route::get('/cortes', [CorteController::class, 'index'])->name('cortes');
        Route::get('/cortes/crear', [CorteController::class, 'create'])->name('cortes.new');
        Route::post('/cortes', [CorteController::class, 'store'])->name('cortes.store');
        Route::get('/corte/{corte}', [CorteController::class, 'show'])->name('cortes.show');
        Route::get('/corte/download/{corte}', [PdfController::class, 'exportCorte'])->name('cortes.export');
        Route::get('/api/notes/{branchId}/searchByFolio/{folio}', [NoteController::class, 'searchNoteByFolio']);
        Route::get('/api/notes/{branch}/{date}', [NoteController::class, 'getNotesByDate'])->name('api.notas.corte');
    });

    // --- Cortes: eliminar y semanales (dueño) ------------------------------------
    Route::middleware('can:cortes.manage')->group(function () {
        Route::delete('/corte/{corte}', [CorteController::class, 'destroy'])->name('cortes.destroy');

        Route::get('/corte_semanales', [CorteSemanalController::class, 'index'])->name('cortes_semanales.index');
        Route::get('/corte_semanales/crear', [CorteSemanalController::class, 'create'])->name('cortes_semanales.create');
        Route::post('/corte_semanal', [CorteSemanalController::class, 'store'])->name('cortes_semanales.store');
        Route::get('/corte_semanal/{corte}', [CorteSemanalController::class, 'show'])->name('cortes_semanales.show');
        Route::delete('/corte_semanal/{corte}', [CorteSemanalController::class, 'destroy'])->name('cortes_semanales.destroy');
        Route::post('/api/export/corte_semanal', [CorteSemanalController::class, 'exportCorteSemanal'])->name('cortes_semanales.export');
        Route::post('/api/export/corte_semanal/pdf', [CorteSemanalController::class, 'exportCorteSemanalPdf'])->name('cortes_semanales.export_pdf');
    });

    // --- Sistema (sólo super_admin; 404 para los demás, la pantalla no se delata) -----
    Route::middleware('hidden:billing.manage')->group(function () {
        Route::get('/admin/pagos-servicio', [ServicePaymentController::class, 'index'])->name('service-payments.index');
        Route::post('/admin/pagos-servicio', [ServicePaymentController::class, 'store'])->name('service-payments.store');
        Route::delete('/admin/pagos-servicio/{servicePayment}', [ServicePaymentController::class, 'destroy'])->name('service-payments.destroy');
    });

    Route::middleware('hidden:users.manage')->group(function () {
        Route::get('/admin/usuarios', [UserController::class, 'index'])->name('users.index');
        Route::get('/admin/usuarios/crear', [UserController::class, 'create'])->name('users.create');
        Route::post('/admin/usuarios', [UserController::class, 'store'])->name('users.store');
        Route::get('/admin/usuarios/{user}', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/admin/usuarios/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/admin/usuarios/{user}/activo', [UserController::class, 'toggleActive'])->name('users.toggle-active');
        Route::post('/admin/usuarios/{user}/entrar', [ImpersonationController::class, 'start'])->name('impersonation.start');
    });

    Route::middleware('hidden:usage.view')->group(function () {
        Route::get('/admin/uso', [UsageController::class, 'index'])->name('usage.index');
    });
});

require __DIR__.'/auth.php';
