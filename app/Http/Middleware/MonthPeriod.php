<?php

namespace App\Http\Middleware;

use App\Domain\Erp\Documents;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns the month picker (?bulan=2026-12) into the from/to range every list and report already
 * understands: the 1st of the month up to its last day, or up to today for the running month.
 * An empty month ("Semua bulan") clears the range.
 */
class MonthPeriod
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->query->has('bulan')) {
            $month = (string) $request->query('bulan');
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
                $start = CarbonImmutable::createFromFormat('!Y-m', $month);
                $end = $start->endOfMonth()->toDateString();
                $today = Documents::today();
                $range = ['from' => $start->toDateString(), 'to' => $start->toDateString() <= $today && $today < $end ? $today : $end];
            } else {
                $range = ['from' => null, 'to' => null];
            }
            $request->query->add($range);
            $request->merge($range);
        }

        return $next($request);
    }
}
