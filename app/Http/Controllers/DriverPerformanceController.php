<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Services\DriverPerformanceService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard kinerja driver — seluruh angka diambil dari database aktual
 * (trip_assignments, trip_requests, driver_attendances).
 */
class DriverPerformanceController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(
            in_array($request->user()?->role?->name, ['SUPERADMIN', 'ADMIN', 'DISPATCHER'], true),
            403
        );

        $service = app(DriverPerformanceService::class);

        $period = $request->query('period', DriverPerformanceService::PERIOD_MONTH);
        if (! array_key_exists($period, DriverPerformanceService::periods())) {
            $period = DriverPerformanceService::PERIOD_MONTH;
        }
        $from = $request->query('from');
        $to = $request->query('to');
        $driverId = $request->query('driver_id');
        $driverId = ($driverId !== null && $driverId !== '') ? (int) $driverId : null;

        $rows = $service->rows($period, $from, $to, $driverId);
        $trend = $service->trend($period, $from, $to, $driverId);

        // Ringkasan agregat periode.
        $summary = [
            'total_drivers' => count($rows),
            'total_trips' => array_sum(array_column($rows, 'total_trips')),
            'completed_trips' => array_sum(array_column($rows, 'completed_trips')),
            'cancelled_trips' => array_sum(array_column($rows, 'cancelled_trips')),
            'rejected_assignments' => array_sum(array_column($rows, 'rejected_assignments')),
            'running_trips' => array_sum(array_column($rows, 'running_trips')),
            'avg_attendance_rate' => count($rows)
                ? round(array_sum(array_map(fn ($r) => (float) ($r['attendance_rate'] ?? 0), $rows)) / count($rows), 1)
                : 0.0,
            'avg_score' => count($rows)
                ? round(array_sum(array_map(fn ($r) => (float) $r['score'], $rows)) / count($rows), 1)
                : 0.0,
        ];

        return Inertia::render('Admin/DriverPerformance', [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'driver_id' => $driverId,
            'periods' => DriverPerformanceService::periods(),
            'rows' => $rows,
            'trend' => $trend,
            'summary' => $summary,
            'drivers' => Driver::with('user')->orderBy('id')->get()->map(fn (Driver $d) => [
                'id' => $d->id,
                'name' => $d->user?->name ?? '-',
            ])->all(),
        ]);
    }
}
