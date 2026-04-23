<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('kategori', ['makan', 'bensin', 'parkir', 'servis', 'tagihan', 'darurat', 'pemasukan', 'tabungan', 'kopi']);
            $table->decimal('jumlah', 15, 2);
            $table->boolean('is_bekal')->default(false);
            $table->string('catatan')->nullable();
            $table->string('sumber_dana')->default('tunai');
            $table->string('pencatat')->default('Maulana');
            $table->timestamps();
        });
    }



    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
