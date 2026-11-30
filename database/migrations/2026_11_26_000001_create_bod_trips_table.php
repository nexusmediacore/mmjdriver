<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pencatatan Trip Board of Director (BOD).
 *
 * Alur sederhana: identitas BOD + tanggal/jam keberangkatan + catatan opsional.
 * Tanpa approval reguler, tanpa penugasan, tanpa laporan perjalanan.
 * Riwayat dipantau Admin / Superadmin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bod_trips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->onDelete('set null');
            $table->string('bod_name', 150);
            // Identitas otomatis dari akun (user_id) bila tersedia.
            $table->foreignId('bod_user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->date('departure_date');
            $table->string('departure_time', 8); // HH:MM — disimpan apa adanya (WIB).
            $table->text('notes')->nullable();
            // TERJADWAL | BERANGKAT | SELESAI_DILAPORKAN
            $table->string('status', 30)->default('TERJADWAL');
            $table->foreignId('status_updated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bod_trips');
    }
};
