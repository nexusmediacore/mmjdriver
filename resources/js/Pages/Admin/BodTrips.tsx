import { Head, router, useForm } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Panel from "@/Components/UI/Panel";
import StatCard from "@/Components/UI/StatCard";
import {
    BriefcaseIcon,
    ClockIcon,
    CheckCircleIcon,
    PaperAirplaneIcon,
    InboxIcon,
} from "@heroicons/react/24/outline";

interface BodTripRow {
    id: number;
    bod_name: string;
    bod_user?: { id: number; name: string } | null;
    departure_date: string;
    departure_time: string;
    notes: string | null;
    status: string;
    status_label: string;
    status_updated_by?: string | null;
    recorded_by?: string | null;
    created_at: string;
}

interface Props {
    trips: BodTripRow[];
    status_labels: Record<string, string>;
    can_manage: boolean;
}

const statusTone = (status: string) =>
    status === "SELESAI_DILAPORKAN"
        ? "bg-[#DCFCE7] text-[#15803D]"
        : status === "BERANGKAT"
          ? "bg-[#DBEAFE] text-[#1D4ED8]"
          : "bg-[#FEF3C7] text-[#B45309]";

export default function AdminBodTrips({
    trips,
    status_labels,
    can_manage,
}: Props) {
    const { data, setData, post, processing, errors, reset } = useForm({
        bod_name: "",
        bod_user_id: "",
        departure_date: new Date().toISOString().split("T")[0],
        departure_time: "",
        notes: "",
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post(route("admin.bod-trips.store"), {
            onSuccess: () =>
                reset("bod_name", "bod_user_id", "departure_time", "notes"),
        });
    };

    const updateStatus = (trip: BodTripRow, status: string) => {
        router.put(
            route("admin.bod-trips.status", { bodTrip: trip.id }),
            { status },
            { preserveScroll: true },
        );
    };

    const scheduled = trips.filter((t) => t.status === "TERJADWAL").length;
    const departed = trips.filter((t) => t.status === "BERANGKAT").length;
    const done = trips.filter((t) => t.status === "SELESAI_DILAPORKAN").length;

    return (
        <AuthenticatedLayout header="Trip Board of Director">
            <Head title="Trip BOD" />

            <div className="py-8 sm:py-10">
                <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <PageHeader
                        eyebrow="Monitoring"
                        title="Trip Board of Director (BOD)"
                        description="Pencatatan keberangkatan BOD — tanpa approval reguler. Laporan perjalanan dilakukan langsung di luar sistem."
                    />

                    <div className="mb-6 grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <StatCard
                            tone="blue"
                            title="Terjadwal"
                            value={scheduled}
                            icon={<InboxIcon className="h-5 w-5" />}
                        />
                        <StatCard
                            tone="green"
                            title="Berangkat"
                            value={departed}
                            icon={<PaperAirplaneIcon className="h-5 w-5" />}
                        />
                        <StatCard
                            tone="purple"
                            title="Selesai Dilaporkan"
                            value={done}
                            icon={<CheckCircleIcon className="h-5 w-5" />}
                        />
                        <StatCard
                            tone="slate"
                            title="Total Pencatatan"
                            value={trips.length}
                            icon={<BriefcaseIcon className="h-5 w-5" />}
                        />
                    </div>

                    {can_manage && (
                        <Panel
                            title="Catat Trip BOD"
                            description="Identitas, tanggal, dan jam keberangkatan. Keperluan dan tujuan tidak wajib diisi."
                        >
                            <form onSubmit={submit} className="space-y-4">
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <label className="mmx-label">
                                            Nama / Identitas BOD{" "}
                                            <span className="text-red-500">
                                                *
                                            </span>
                                        </label>
                                        <input
                                            type="text"
                                            value={data.bod_name}
                                            onChange={(e) =>
                                                setData(
                                                    "bod_name",
                                                    e.target.value,
                                                )
                                            }
                                            className="mmx-input"
                                            placeholder="Nama BOD yang berangkat"
                                            required
                                        />
                                        {errors.bod_name && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {errors.bod_name}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mmx-label">
                                            Akun Pengguna BOD (opsional)
                                        </label>
                                        <input
                                            type="text"
                                            value={data.bod_user_id}
                                            onChange={(e) =>
                                                setData(
                                                    "bod_user_id",
                                                    e.target.value,
                                                )
                                            }
                                            className="mmx-input"
                                            placeholder="Kosongkan bila tidak terkait akun"
                                        />
                                        {errors.bod_user_id && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {errors.bod_user_id}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mmx-label">
                                            Tanggal Keberangkatan{" "}
                                            <span className="text-red-500">
                                                *
                                            </span>
                                        </label>
                                        <input
                                            type="date"
                                            value={data.departure_date}
                                            onChange={(e) =>
                                                setData(
                                                    "departure_date",
                                                    e.target.value,
                                                )
                                            }
                                            className="mmx-input"
                                            required
                                        />
                                        {errors.departure_date && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {errors.departure_date}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mmx-label">
                                            Jam Keberangkatan (WIB){" "}
                                            <span className="text-red-500">
                                                *
                                            </span>
                                        </label>
                                        <input
                                            type="time"
                                            value={data.departure_time}
                                            onChange={(e) =>
                                                setData(
                                                    "departure_time",
                                                    e.target.value,
                                                )
                                            }
                                            className="mmx-input"
                                            required
                                        />
                                        {errors.departure_time && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {errors.departure_time}
                                            </p>
                                        )}
                                    </div>
                                </div>
                                <div>
                                    <label className="mmx-label">
                                        Catatan Tambahan (opsional)
                                    </label>
                                    <textarea
                                        value={data.notes}
                                        onChange={(e) =>
                                            setData("notes", e.target.value)
                                        }
                                        className="mmx-input"
                                        rows={2}
                                        placeholder="Catatan tambahan (opsional)"
                                    />
                                </div>
                                <div>
                                    <button
                                        type="submit"
                                        disabled={processing}
                                        className="mmj-btn mmj-btn-primary px-4 py-2 text-sm disabled:opacity-60"
                                    >
                                        Simpan Pencatatan Trip BOD
                                    </button>
                                </div>
                            </form>
                        </Panel>
                    )}

                    <div className="mt-8 overflow-x-auto rounded-xl border border-[#E2E8F0] bg-white">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b-2 border-[#E2E8F0] bg-[#F8FAFC] text-left text-xs uppercase tracking-wide text-[#64748B]">
                                    <th className="px-4 py-3 font-semibold">
                                        Nama BOD
                                    </th>
                                    <th className="px-4 py-3 font-semibold">
                                        Tanggal
                                    </th>
                                    <th className="px-4 py-3 font-semibold">
                                        Jam
                                    </th>
                                    <th className="px-4 py-3 font-semibold">
                                        Catatan
                                    </th>
                                    <th className="px-4 py-3 font-semibold">
                                        Status
                                    </th>
                                    <th className="px-4 py-3 font-semibold">
                                        Waktu Pencatatan
                                    </th>
                                    {can_manage && (
                                        <th className="px-4 py-3 font-semibold">
                                            Aksi
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {trips.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={can_manage ? 7 : 6}
                                            className="px-4 py-8 text-center text-sm text-[#94A3B8]"
                                        >
                                            Belum ada pencatatan Trip BOD.
                                        </td>
                                    </tr>
                                ) : (
                                    trips.map((trip) => (
                                        <tr
                                            key={trip.id}
                                            className="border-b border-[#F1F5F9] hover:bg-[#F8FAFC]"
                                        >
                                            <td className="px-4 py-3 font-medium text-[#0F172A]">
                                                {trip.bod_name}
                                                {trip.bod_user && (
                                                    <span className="block text-xs text-[#94A3B8]">
                                                        via akun:{" "}
                                                        {trip.bod_user.name}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                {trip.departure_date}
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                <ClockIcon className="mr-1 inline h-4 w-4 text-[#64748B]" />
                                                {trip.departure_time} WIB
                                            </td>
                                            <td className="px-4 py-3 text-[#475569]">
                                                {trip.notes || "-"}
                                            </td>
                                            <td className="px-4 py-3">
                                                <span
                                                    className={`rounded px-2 py-0.5 text-xs font-semibold ${statusTone(trip.status)}`}
                                                >
                                                    {trip.status_label}
                                                </span>
                                                {trip.status_updated_by && (
                                                    <span className="block text-xs text-[#94A3B8]">
                                                        oleh{" "}
                                                        {trip.status_updated_by}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-xs text-[#64748B]">
                                                {trip.created_at}
                                                {trip.recorded_by && (
                                                    <span className="block">
                                                        oleh {trip.recorded_by}
                                                    </span>
                                                )}
                                            </td>
                                            {can_manage && (
                                                <td className="px-4 py-3">
                                                    <select
                                                        value={trip.status}
                                                        onChange={(e) =>
                                                            updateStatus(
                                                                trip,
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="rounded border border-[#E2E8F0] px-2 py-1 text-xs"
                                                    >
                                                        {Object.entries(
                                                            status_labels,
                                                        ).map(
                                                            ([
                                                                value,
                                                                label,
                                                            ]) => (
                                                                <option
                                                                    key={value}
                                                                    value={
                                                                        value
                                                                    }
                                                                >
                                                                    {label}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </td>
                                            )}
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
