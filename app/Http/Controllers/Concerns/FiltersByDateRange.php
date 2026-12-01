<?php

namespace App\Http\Controllers\Concerns;

use Carbon\Carbon;

trait FiltersByDateRange
{
    /**
     * [desde, hasta] del periodo en fechas del negocio (México); null = todo el tiempo.
     * CUSTOM toma ?desde= y ?hasta= (si falta una, es un solo día; si vienen al revés, se voltean).
     */
    private function dateRange(?string $date): ?array
    {
        $now = now(config('app.business_timezone'));
        $range = fn ($from, $to) => [$from->toDateString(), $to->toDateString()];

        if ($date === 'CUSTOM') {
            $parse = function ($value) {
                try {
                    return $value ? Carbon::createFromFormat('Y-m-d', $value)->startOfDay() : null;
                } catch (\Throwable) {
                    return null;
                }
            };
            $from = $parse(request('desde'));
            $to = $parse(request('hasta'));
            if (! $from && ! $to) {
                return null;
            }
            $from ??= $to;
            $to ??= $from;

            return $from->gt($to) ? $range($to, $from) : $range($from, $to);
        }

        return match ($date) {
            'TODAY' => $range($now, $now),
            'YESTERDAY' => $range($now->copy()->subDay(), $now->copy()->subDay()),
            'THIS_WEEK' => $range($now->copy()->startOfWeek(Carbon::MONDAY), $now->copy()->endOfWeek(Carbon::SUNDAY)),
            'LAST_WEEK' => $range($now->copy()->subWeek()->startOfWeek(Carbon::MONDAY), $now->copy()->subWeek()->endOfWeek(Carbon::SUNDAY)),
            'THIS_MONTH' => $range($now->copy()->startOfMonth(), $now->copy()->endOfMonth()),
            'LAST_MONTH' => $range($now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()),
            'THIS_YEAR' => $range($now->copy()->startOfYear(), $now->copy()->endOfYear()),
            'LAST_YEAR' => $range($now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()),
            default => null,
        };
    }
}
