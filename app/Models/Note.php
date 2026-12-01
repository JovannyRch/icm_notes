<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Note extends Model
{
    /** notes.source: venta de mostrador o nota capturada en el formulario (lo pone el servidor). */
    public const SOURCE_CAJA = 'caja';

    public const SOURCE_NOTA = 'nota';

    /**
     * delivery_status que significan "todavía no se le entrega al cliente" (ni cancelada, ni ya
     * entregada). Usado por el filtro "Pendientes de entrega (todas)" de la lista de Notas, para
     * no tener que probar cada uno de estos a mano (`resources/js/const.ts`'s `PENDING_DELIVERY_FILTER_VALUE`).
     */
    public const PENDING_DELIVERY_STATUSES = ['pagado_x_enviar', 'pagador_x_recoger', 'acuenta_x_enviar', 'acuenta_x_recoger', 'pendiente'];

    protected $fillable = [
        'folio',
        'customer',
        'date',
        'total',
        'advance',
        'balance',
        'status',
        'purchase_status',
        'notes',
        'branch_id',
        'purchase_total',
        'sale_total',
        'payment_method',
        'delivery_status',
        'archived',
        'sale_total',
        'payment_method',
        'flete',
        'card',
        'transfer',
        'cash',
        'discount',       // descuento sobre el total de la nota (importe); sale_total ya es neto
        'cash_received',  // efectivo entregado por el cliente; el cambio se deriva
        'customer_phone',
        'customer_address',
        // user_id (quién vendió) y code (código del documento) no son asignables en masa.
        // card2/transfer2/cash2/second_payment_date quedan como columnas legacy:
        // los pagos viven en note_payments desde la migración de N pagos.
    ];

    /** Alfabeto sin 0/O ni 1/I/L: el código se puede dictar o teclear desde el ticket. */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    protected static function booted(): void
    {
        static::creating(function (Note $note) {
            $note->code ??= self::generateCode();
        });
    }

    /** Código único del documento (para el QR del ticket). 31^10 combinaciones. */
    public static function generateCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (static::query()->where('code', $code)->exists());

        return $code;
    }

    /**
     * Código de nota dentro de lo que se escaneó o tecleó: el enlace del QR (…/v/CODIGO)
     * o el código solo. Un código suelto debe traer al menos una letra, para no confundirlo
     * con un folio numérico. null si no parece código.
     */
    public static function extractCode(?string $text): ?string
    {
        $text = trim((string) $text);
        if (preg_match('#/v/([2-9A-HJKMNP-Z]{10})(?:[/?\#]|$)#i', $text, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/^[2-9A-HJKMNP-Z]{10}$/i', $text) && preg_match('/[A-Z]/i', $text)) {
            return strtoupper($text);
        }

        return null;
    }

    /**
     * Siguiente folio de la sucursal: sigue a la ÚLTIMA nota dada de alta con folio
     * numérico (por orden de creación, no el valor más alto que alguna vez existió). Si
     * alguna vez se usó un folio numérico atípico (una racha vieja, un error) y después
     * el negocio volvió a folios chicos a mano, esto sigue esa corrección en vez de
     * quedarse pegado para siempre al pico viejo — eso pasó de verdad: una sucursal se
     * quedó en folios de 3300+ de una racha de agosto mientras la numeración real seguía
     * en 300s, y el campo sugería 3348 en automático sin parar.
     */
    public static function nextFolio(int $branchId): string
    {
        // Se compara en PHP: castear texto a número difiere (y truena en Postgres) entre motores.
        foreach (static::query()->where('branch_id', $branchId)->orderByDesc('id')->select('folio')->cursor() as $note) {
            $folio = trim((string) $note->folio);
            if ($folio !== '' && ctype_digit($folio) && strlen($folio) <= 15) {
                return (string) ((int) $folio + 1);
            }
        }

        return '1';
    }

    /**
     * Folio listo para una nota nueva: el que mandaron si no está en uso, o el siguiente
     * de la sucursal si viene vacío o ya lo tiene otra nota. Sólo revisa duplicados en
     * folios numéricos (los manuales, como "MANUAL-7", se respetan tal cual se escriban:
     * el folio no es único a propósito, ver CLAUDE.md). Llamar con la sucursal ya
     * bloqueada (`lockForUpdate`) para que dos altas simultáneas no se encimen.
     */
    public static function folioForNewNote(int $branchId, string $folio): string
    {
        $folio = trim($folio);
        if ($folio === '') {
            return static::nextFolio($branchId);
        }

        if (ctype_digit($folio) && static::query()->where('branch_id', $branchId)->where('folio', $folio)->exists()) {
            return static::nextFolio($branchId);
        }

        return $folio;
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function payments()
    {
        return $this->hasMany(NotePayment::class)->orderBy('position');
    }

    public function items()
    {
        return $this->hasMany(NoteProduct::class);
    }

    /**
     * Recalcula los agregados derivados de los pagos y los persiste.
     *
     * notes.cash/card/transfer son la suma de TODOS los pagos (así los consumen
     * el corte, el PDF y los reportes); advance es el total abonado y balance lo
     * que resta. Antes esto lo calculaba el navegador.
     */
    public function recalculateTotalsFromPayments(): void
    {
        $payments = $this->payments()->get();

        $cash = (float) $payments->sum('cash');
        $card = (float) $payments->sum('card');
        $transfer = (float) $payments->sum('transfer');
        $advance = $cash + $card + $transfer;

        $this->forceFill([
            'cash' => $cash,
            'card' => $card,
            'transfer' => $transfer,
            'advance' => $advance,
            'balance' => (float) $this->sale_total - $advance,
        ])->save();
    }
}
