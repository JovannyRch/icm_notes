<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    public const SUPER_ADMIN = 'super_admin';

    public const OWNER = 'owner';

    public const CASHIER = 'cashier';

    /** Mismos valores por omisión que la columna, para modelos recién creados. */
    protected $attributes = [
        'role' => self::OWNER,
        'active' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * role, active, permissions y max_discount_percent NO son asignables en masa:
     * ningún formulario (p. ej. el del perfil) debe poder elevar sus permisos. Se
     * asignan explícitamente con forceFill() desde la administración de usuarios.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'permissions',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'permissions' => 'array',
            'max_discount_percent' => 'float',
        ];
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)->withTimestamps();
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::SUPER_ADMIN;
    }

    public function isCashier(): bool
    {
        return $this->role === self::CASHIER;
    }

    /**
     * Compra en el corte: a diferencia de `costs.view` (Mis ventas, Notas, el catálogo),
     * aquí no es configurable por cajero — un cajero nunca la ve, ni con `costs.view`
     * encendido para que vea el costo del material en otras pantallas; el dueño siempre sí.
     */
    public function canSeeCorteCosts(): bool
    {
        return ! $this->isCashier() && $this->can('costs.view');
    }

    /**
     * Semana de cortes a la que está limitado (lunes a domingo, hora del negocio), o null si
     * ve cualquier fecha. Sin `cortes.history` el cajero sólo ve y hace los cortes de la
     * semana en curso; el dueño siempre lo tiene.
     *
     * @return array{0: string, 1: string}|null
     */
    public function corteWeek(): ?array
    {
        if ($this->can('cortes.history')) {
            return null;
        }
        $today = now(config('app.business_timezone'));

        return [
            $today->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            $today->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(),
        ];
    }

    public function canSeeCorteDate(string $date): bool
    {
        $week = $this->corteWeek();
        $date = substr($date, 0, 10);

        return $week === null || ($date >= $week[0] && $date <= $week[1]);
    }

    /**
     * ¿Tiene el permiso? (ver config/permissions.php)
     *  - inactivo: nada.
     *  - super_admin: todo.
     *  - owner: todo salvo lo marcado super_admin_only (también puede vender en caja).
     *  - cashier: sólo permisos configurables, con su valor por usuario o el de la plantilla.
     */
    public function hasPermission(string $ability): bool
    {
        // Ojo: las llaves llevan punto (notes.manage); config('a.b.notes.manage') las
        // tomaría como anidadas. Se lee el catálogo completo y se indexa a mano.
        $definition = config('permissions.abilities')[$ability] ?? null;
        if (! $definition || ! $this->active) {
            return false;
        }

        return match ($this->role) {
            self::SUPER_ADMIN => true,
            self::OWNER => empty($definition['super_admin_only']),
            self::CASHIER => ! empty($definition['cashier'])
                && (bool) (($this->permissions ?? [])[$ability] ?? $definition['default'] ?? false),
            default => false,
        };
    }

    /** Permisos concedidos, para el frontend (navegación y botones). */
    public function grantedPermissions(): array
    {
        return array_values(array_filter(
            array_keys(config('permissions.abilities')),
            fn ($ability) => $this->hasPermission($ability)
        ));
    }

    /** Sucursales en las que puede trabajar: todas para owner y super_admin. */
    public function accessibleBranchIds(): array
    {
        if (! $this->isCashier()) {
            return Branch::orderBy('id')->pluck('id')->all();
        }

        return $this->branches()->orderBy('branches.id')->pluck('branches.id')->all();
    }

    public function canAccessBranch(?int $branchId): bool
    {
        return $branchId !== null && in_array($branchId, $this->accessibleBranchIds(), true);
    }
}
