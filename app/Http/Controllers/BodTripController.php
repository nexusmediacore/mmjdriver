<?php

namespace App\Http\Controllers;

use App\Models\BodTrip;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pencatatan Trip Board of Director (BOD).
 *
 * Role berwenang: SUPERADMIN & ADMIN (validasi di backend, bukan hanya
 * menyembunyikan tombol). Alur sederhana tanpa approval reguler.
 */
class BodTripController extends Controller
{
    /**
     * Role yang boleh mencatat / memperbarui Trip BOD.
     *
     * @return array<int, string>
     */
    public static function allowedRoles(): array
    {
        return ['SUPERADMIN', 'ADMIN'];
    }

    public function index(): Response
    {
        abort_unless($this->allowed(), 403, 'Hanya Admin / Superadmin yang dapat membuka Trip BOD.');

        $trips = BodTrip::with(['recorder', 'bodUser', 'statusUpdater'])
            ->orderByDesc('departure_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (BodTrip $trip) => [
                'id' => $trip->id,
                'bod_name' => $trip->bod_name,
                'bod_user' => $trip->bodUser ? ['id' => $trip->bodUser->id, 'name' => $trip->bodUser->name] : null,
                // departure_time disimpan apa adanya "HH:MM" (WIB) — tanpa konversi.
                'departure_date' => $trip->departure_date?->toDateString(),
                'departure_time' => $trip->departure_time,
                'notes' => $trip->notes,
                'status' => $trip->status,
                'status_label' => $trip->statusLabel(),
                'status_updated_by' => $trip->statusUpdater?->name,
                'recorded_by' => $trip->recorder?->name,
                'created_at' => $trip->created_at?->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Admin/BodTrips', [
            'trips' => $trips,
            'status_labels' => BodTrip::statusLabels(),
            'can_manage' => $this->allowed(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->allowed(), 403, 'Hanya Admin / Superadmin yang dapat mencatat Trip BOD.');

        $validated = $request->validate([
            'bod_name' => 'required|string|max:150',
            'bod_user_id' => 'nullable|integer|exists:users,id',
            'departure_date' => 'required|date',
            // Jam keberangkatan disimpan apa adanya "HH:MM" — tidak dikonversi.
            'departure_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'notes' => 'nullable|string|max:2000',
        ], [
            'departure_time.required' => 'Jam keberangkatan wajib diisi.',
            'departure_time.regex' => 'Format jam keberangkatan tidak valid (contoh: 07:30).',
        ]);

        $user = Auth::user();

        // Identitas BOD otomatis dari akun pengguna bila tersedia.
        if (empty($validated['bod_user_id']) && $user->department?->code === 'BOD') {
            $validated['bod_user_id'] = $user->id;
            $validated['bod_name'] = $validated['bod_name'] ?: $user->name;
        }

        BodTrip::create([
            ...$validated,
            'recorded_by' => $user->id,
            'status' => BodTrip::STATUS_SCHEDULED,
        ]);

        return back()->with('success', 'Pencatatan Trip BOD berhasil disimpan.');
    }

    /**
     * Perbarui status Trip BOD oleh petugas berwenang.
     */
    public function updateStatus(Request $request, BodTrip $bodTrip): RedirectResponse
    {
        abort_unless($this->allowed(), 403, 'Hanya Admin / Superadmin yang dapat memperbarui status Trip BOD.');

        $validated = $request->validate([
            'status' => 'required|in:'.implode(',', BodTrip::statusLabels() ? array_keys(BodTrip::statusLabels()) : []),
        ]);

        $bodTrip->update([
            'status' => $validated['status'],
            'status_updated_by' => Auth::id(),
        ]);

        return back()->with('success', 'Status Trip BOD diperbarui.');
    }

    protected function allowed(): bool
    {
        return in_array(Auth::user()?->role?->name, self::allowedRoles(), true);
    }
}
