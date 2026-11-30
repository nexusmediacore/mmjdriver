<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverAttendance;
use App\Models\TripAssignment;
use App\Models\TripRequest;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Statistik kinerja driver berdasarkan DATA AKTUAL dari database:
 * trip_assignments (penugasan diterima / ditolak), trip_requests
 * (perjalanan selesai / dibatalkan / berjalan), dan driver_attendances
 * (kehadiran). Tidak ada angka manual.
 */
class DriverPerformanceService
{
    public const PERIOD_TODAY = 'today';

    public const PERIOD_WEEK = 'week';

    public const PERIOD_MONTH = 'month';

    public const PERIOD_YEAR = 'year';

    public const PERIOD_CUSTOM = 'custom';

    /**
     * Rentang tanggal [start, end] untuk periode terpilih.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function range(string $period, ?string $from = null, ?string $to = null): array
    {
        $today = CarbonImmutable::today();

        return match ($period) {
            self::PERIOD_WEEK => [$today->startOfWeek(), $today->endOfWeek()],
            self::PERIOD_MONTH => [$today->startOfMonth(), $today->endOfMonth()],
            self::PERIOD_YEAR => [$today->startOfYear(), $today->endOfYear()],
            self::PERIOD_CUSTOM => [
                CarbonImmutable::parse($from ?: $today->toDateString())->startOfDay(),
                CarbonImmutable::parse($to ?: $today->toDateString())->endOfDay(),
            ],
            default => [$today->startOfDay(), $today->endOfDay()],
        };
    }

    public static function periods(): array
    {
        return [
            self::PERIOD_TODAY => 'Hari Ini',
            self::PERIOD_WEEK => 'Minggu Ini',
            self::PERIOD_MONTH => 'Bulan Ini',
            self::PERIOD_YEAR => 'Tahun Ini',
            self::PERIOD_CUSTOM => 'Rentang Khusus',
        ];
    }

    /**
     * Statistik per driver untuk satu periode.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $period, ?string $from = null, ?string $to = null, ?int $driverId = null): array
    {
        [$start, $end] = $this->range($period, $from, $to);

        $drivers = Driver::with('user')
            ->when($driverId, fn ($q) => $q->whereKey($driverId))
            ->orderBy('id')
            ->get();

        // Penugasan per driver pada periode (ACCEPTED / REJECTED / PENDING).
        $assignments = TripAssignment::query()
            ->where('role', TripAssignment::ROLE_MAIN)
            ->whereBetween('assigned_at', [$start->startOfDay(), $end->endOfDay()])
            ->when($driverId, fn ($q) => $q->where('driver_id', $driverId))
            ->get()
            ->groupBy('driver_id');

        // Trip yang ditugaskan / diselesaikan / dibatalkan pada periode.
        $trips = TripRequest::query()
            ->whereBetween('created_at', [$start->startOfDay(), $end->endOfDay()])
            ->when($driverId, fn ($q) => $q->where('assigned_driver_id', $driverId))
            ->get()
            ->groupBy('assigned_driver_id');

        // Absensi pada periode.
        $attendances = DriverAttendance::query()
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->when($driverId, fn ($q) => $q->where('driver_id', $driverId))
            ->get()
            ->groupBy('driver_id');

        // Hari kerja dalam periode (Senin-Sabtu, tanggal sudah lewat).
        $workdays = 0;
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            if ($day->dayOfWeek !== Carbon::SUNDAY && $day->lte(CarbonImmutable::today())) {
                $workdays++;
            }
        }

        $today = CarbonImmutable::today();

        return $drivers->map(function (Driver $driver) use ($assignments, $trips, $attendances, $workdays) {
            $driverAssignments = $assignments->get($driver->id, collect());
            $driverTrips = $trips->get($driver->id, collect());
            $driverAttendances = $attendances->get($driver->id, collect());

            $accepted = $driverAssignments->where('driver_response', TripAssignment::RESPONSE_ACCEPTED)->count();
            $rejected = $driverAssignments->where('driver_response', TripAssignment::RESPONSE_REJECTED)->count();
            $pending = $driverAssignments->where('driver_response', TripAssignment::RESPONSE_PENDING)->count();
            $responded = $accepted + $rejected;

            $totalTrips = $driverTrips->count();
            $completed = $driverTrips->where('status', TripRequest::STATUS_COMPLETED)->count();
            $cancelled = $driverTrips->where('status', TripRequest::STATUS_CANCELLED)->count();
            $running = $driverTrips->whereIn('status', TripRequest::activeStatuses())->count();

            $present = $driverAttendances->whereNotNull('clock_in_at')->count();
            $late = $driverAttendances->where('is_late', true)->count();
            // Hari tanpa catatan absensi: hanya hari kerja yang sudah lewat
            // dan driver sedang aktif (bukan sakit / cuti / off).
            $absent = max(
                0,
                ($driver->isInactive() ? $workdays : $workdays) - $present
            );

            // Persentase — dibagi oleh pembanding yang adil:
            // - Penyelesaian: perjalanan selesai / total perjalanan yang tidak
            //   dibatalkan perusahaan (dibatalkan TIDAK menghukum driver).
            $completableTrips = max(1, $totalTrips - $cancelled);
            $completionRate = round(min(100, $completed / $completableTrips * 100), 1);
            // - Penerimaan penugasan: dari penugasan yang sudah direspons driver.
            $acceptanceRate = $responded > 0 ? round($accepted / $responded * 100, 1) : null;
            // - Kehadiran: dari hari kerja yang sudah lewat.
            $attendanceRate = $workdays > 0 ? round(min(100, $present / $workdays * 100), 1) : null;

            return [
                'driver_id' => $driver->id,
                'driver_name' => $driver->user?->name ?? '-',
                'driver_status' => $driver->status,
                // A. Perjalanan
                'total_trips' => $totalTrips,
                'completed_trips' => $completed,
                'cancelled_trips' => $cancelled,
                'rejected_assignments' => $rejected,
                'running_trips' => $running,
                // B. Kehadiran
                'present_days' => $present,
                'late_days' => $late,
                'absent_days' => $absent,
                'attendance_rate' => $attendanceRate,
                // C. Kinerja
                'completion_rate' => $completionRate,
                'acceptance_rate' => $acceptanceRate,
                'accepted_assignments' => $accepted,
                'pending_assignments' => $pending,
                'score' => $this->score($completionRate, $attendanceRate, $acceptanceRate),
            ];
        })->values()->all();
    }

    /**
     * Indikator penilaian kinerja gabungan (0-100), dari data aktual:
     * 50% penyelesaian perjalanan + 30% kehadiran + 20% penerimaan penugasan.
     * Tingkat penerimaan null (belum ada respons) tidak menurunkan nilai.
     */
    protected function score(float $completionRate, ?float $attendanceRate, ?float $acceptanceRate): float
    {
        $acceptance = $acceptanceRate ?? 100.0;
        $attendance = $attendanceRate ?? 100.0;
        $score = 0.5 * $completionRate + 0.3 * $attendance + 0.2 * $acceptance;

        return round(max(0, min(100, $score)), 1);
    }

    /**
     * Tren kinerja per periode (untuk grafik line): jumlah perjalanan
     * selesai per tanggal / bulan tergantung panjang periode.
     *
     * @return array<int, array{label: string, completed: int}>
     */
    public function trend(string $period, ?string $from = null, ?string $to = null, ?int $driverId = null): array
    {
        [$start, $end] = $this->range($period, $from, $to);

        $query = TripRequest::query()
            ->whereIn('status', [TripRequest::STATUS_COMPLETED])
            ->whereBetween('completed_at', [$start->startOfDay(), $end->endOfDay()])
            ->when($driverId, fn ($q) => $q->where('assigned_driver_id', $driverId));

        $groupByMonth = $start->diffInDays($end) > 92;
        $format = $groupByMonth ? 'Y-m' : 'Y-m-d';

        $counts = $query
            ->get()
            ->groupBy(fn (TripRequest $t) => optional($t->completed_at)->format($format))
            ->map(fn ($group) => $group->count());

        $labels = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $key = $day->format($format);
            if (! in_array($key, $labels, true)) {
                $labels[] = $key;
            }
        }

        return collect($labels)
            ->map(fn (string $label) => [
                'label' => $groupByMonth
                    ? Carbon::createFromFormat('Y-m', $label)->translatedFormat('M Y')
                    : Carbon::parse($label)->translatedFormat('d M'),
                'completed' => $counts->get($label, 0),
            ])
            ->values()
            ->all();
    }
}
