<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverAttendance;
use App\Models\DriverStatusLog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Agregasi rekap absensi driver per periode:
 * daily / weekly / monthly / yearly. Logika pencatatan absensi
 * (DriverAttendanceService) tetap tidak berubah.
 */
class AttendanceRecapService
{
    public const MODE_DAILY = 'daily';

    public const MODE_WEEKLY = 'weekly';

    public const MODE_MONTHLY = 'monthly';

    public const MODE_YEARLY = 'yearly';

    /**
     * Hitung rentang [start, end] untuk mode & anchor tanggal.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, label: string}
     */
    public function range(string $mode, ?string $anchor = null): array
    {
        $anchor = CarbonImmutable::parse($anchor ?? Carbon::today()->toDateString());

        return match ($mode) {
            self::MODE_WEEKLY => [
                $anchor->startOfWeek(Carbon::MONDAY),
                $anchor->endOfWeek(Carbon::SUNDAY),
                'Minggu '.$anchor->startOfWeek(Carbon::MONDAY)->format('d M').' - '.$anchor->endOfWeek(Carbon::SUNDAY)->format('d M Y'),
            ],
            self::MODE_MONTHLY => [
                $anchor->startOfMonth(),
                $anchor->endOfMonth(),
                $anchor->translatedFormat('F Y'),
            ],
            self::MODE_YEARLY => [
                $anchor->startOfYear(),
                $anchor->endOfYear(),
                (string) $anchor->year,
            ],
            default => [
                $anchor->startOfDay(),
                $anchor->endOfDay(),
                $anchor->translatedFormat('d F Y'),
            ],
        };
    }

    /**
     * Baris rekap absensi (dengan agregasi status kehadiran).
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $mode, ?string $anchor = null): array
    {
        [$start, $end] = $this->range($mode, $anchor);

        $attendances = DriverAttendance::with('driver.user')
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->orderBy('date')
            ->orderBy('clock_in_at')
            ->get();

        $drivers = Driver::with('user')->orderBy('id')->get();

        // Baris per driver dengan rekap agregat kehadiran.
        return $drivers->map(function (Driver $driver) use ($attendances) {
            $records = $attendances->where('driver_id', $driver->id);

            $present = $records->whereNotNull('clock_in_at')->count();
            $late = $records->where('is_late', true)->count();
            $clockedOut = $records->whereNotNull('clock_out_at')->count();

            $totalMinutes = $records
                ->map(fn (DriverAttendance $a) => $a->workDurationMinutes())
                ->filter()
                ->sum();

            $latenessMinutes = (int) $records->sum('lateness_minutes');

            return [
                'driver_id' => $driver->id,
                'driver_name' => $driver->user?->name ?? '-',
                'driver_status' => $driver->status,
                'records' => $records->map(fn (DriverAttendance $a) => [
                    'id' => $a->id,
                    'date' => $a->date?->toDateString(),
                    'clock_in_at' => $a->clock_in_at?->toIso8601String(),
                    'clock_out_at' => $a->clock_out_at?->toIso8601String(),
                    'clock_in_photo_path' => $a->clock_in_photo_path,
                    'clock_out_photo_path' => $a->clock_out_photo_path,
                    'is_late' => (bool) $a->is_late,
                    'lateness_minutes' => (int) ($a->lateness_minutes ?? 0),
                    'work_duration_minutes' => $a->workDurationMinutes(),
                ])->values()->all(),
                'summary' => [
                    'present' => $present,
                    'late' => $late,
                    'clocked_out' => $clockedOut,
                    'total_minutes' => $totalMinutes,
                    'lateness_minutes' => $latenessMinutes,
                ],
            ];
        })->values()->all();
    }

    /**
     * Ringkasan agregat seluruh driver untuk periode terpilih.
     *
     * @return array<string, mixed>
     */
    public function summary(string $mode, ?string $anchor = null): array
    {
        [$start, $end] = $this->range($mode, $anchor);

        $attendances = DriverAttendance::whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->get();

        $totalDrivers = Driver::count();

        return [
            'total_drivers' => $totalDrivers,
            'present' => $attendances->whereNotNull('clock_in_at')->count(),
            'late' => $attendances->where('is_late', true)->count(),
            'clocked_out' => $attendances->whereNotNull('clock_out_at')->count(),
            'total_work_minutes' => (int) $attendances->map(fn (DriverAttendance $a) => $a->workDurationMinutes())->filter()->sum(),
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
        ];
    }

    public static function modes(): array
    {
        return [
            self::MODE_DAILY => 'Harian',
            self::MODE_WEEKLY => 'Mingguan',
            self::MODE_MONTHLY => 'Bulanan',
            self::MODE_YEARLY => 'Tahunan',
        ];
    }

    /**
     * Status driver yang berarti TIDAK HADIR untuk kerja (bukan alpa).
     * Diambil dari status yang sudah ada di sistem — tidak membuat kategori baru.
     */
    public const ABSENT_STATUSES = [
        Driver::STATUS_SICK => 'Sakit',
        Driver::STATUS_LEAVE => 'Cuti',
        Driver::STATUS_OFF_DUTY => 'Izin (Off)',
        Driver::STATUS_UNAVAILABLE => 'Tidak Tersedia',
    ];

    /**
     * Rekap driver TIDAK HADIR pada periode terpilih.
     *
     * Sumber data:
     * 1. driver_status_logs — perubahan status ke SICK / LEAVE / OFF_DUTY /
     *    UNAVAILABLE selama periode. Driver ini TIDAK dihitung Alpa.
     * 2. Alpa — driver aktif pada hari kerja (Senin-Sabtu) tanpa catatan
     *    absensi DAN tanpa status tidak bekerja. Hari Minggu dan hari yang
     *    belum lewat tidak dinilai.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * @param  ?int  $driverId  filter berdasarkan driver tertentu
     * @param  ?string  $status  filter status kehadiran (Alpa / Sakit / Cuti / ...)
     */
    public function absentRows(string $mode, ?string $anchor = null, ?int $driverId = null, ?string $status = null): array
    {
        [$start, $end] = $this->range($mode, $anchor);

        $rows = [];

        // 1) Driver berstatus tidak bekerja selama periode.
        $logs = DriverStatusLog::with('driver.user')
            ->whereIn('to_status', array_keys(self::ABSENT_STATUSES))
            ->whereBetween('created_at', [$start->startOfDay(), $end->endOfDay()])
            ->orderBy('created_at')
            ->get();

        foreach ($logs as $log) {
            $rows[] = [
                'driver_id' => $log->driver_id,
                'driver_name' => $log->driver?->user?->name ?? '-',
                'date' => $log->created_at?->toDateString(),
                'day' => $log->created_at?->translatedFormat('l'),
                'status' => self::ABSENT_STATUSES[$log->to_status] ?? $log->to_status,
                'reason' => $log->reason ?: ($log->driver->notes ?? null),
                'recorded_at' => $log->created_at?->format('Y-m-d H:i:s'),
            ];
        }

        // 2) Alpa: aktif tapi tanpa catatan absensi pada hari kerja.
        $drivers = Driver::with('user')->get()->keyBy('id');
        $attendanceKeys = DriverAttendance::query()
            ->whereDate('date', '>=', $start->toDateString())
            ->whereDate('date', '<=', $end->toDateString())
            ->get(['driver_id', 'date'])
            ->map(fn (DriverAttendance $a) => $a->date?->toDateString().'|'.$a->driver_id)
            ->all();

        $attendanceKeys = array_flip($attendanceKeys);
        $today = Carbon::today()->toDateString();

        foreach (CarbonImmutable::parse($start)->daysUntil($end->endOfDay()) as $day) {
            $date = $day->toDateString();

            // Hari Minggu bukan hari kerja; tanggal depan belum bisa dinilai.
            if ($day->dayOfWeek === Carbon::SUNDAY || $date > $today) {
                continue;
            }

            foreach ($drivers as $driver) {
                if (array_key_exists($date.'|'.$driver->id, $attendanceKeys)) {
                    continue;
                }

                // Status tidak bekerja sudah tercakup di poin 1.
                if ($driver->isInactive()) {
                    continue;
                }

                $rows[] = [
                    'driver_id' => $driver->id,
                    'driver_name' => $driver->user?->name ?? '-',
                    'date' => $date,
                    'day' => $day->translatedFormat('l'),
                    'status' => 'Alpa',
                    'reason' => 'Tidak ada catatan absensi dan tidak ada status sakit/cuti/off.',
                    'recorded_at' => $date.' '.Carbon::now()->format('H:i:s'),
                ];
            }
        }

        // Filter opsional: driver tertentu / status kehadiran tertentu.
        if ($driverId !== null) {
            $rows = array_values(array_filter($rows, fn ($row) => (int) $row['driver_id'] === (int) $driverId));
        }
        if ($status !== null && $status !== '') {
            $rows = array_values(array_filter($rows, fn ($row) => strcasecmp((string) $row['status'], $status) === 0));
        }

        // Hindari data ganda: satu driver + tanggal + status hanya sekali.
        return collect($rows)
            ->unique(fn ($row) => $row['driver_id'].'|'.$row['date'].'|'.$row['status'])
            ->sortBy([['date', 'asc'], ['driver_name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Pilihan filter status untuk tabel Tidak Hadir.
     *
     * @return array<string, string>
     */
    public static function absentStatuses(): array
    {
        return ['Alpa' => 'Alpa'] + self::ABSENT_STATUSES;
    }
}
