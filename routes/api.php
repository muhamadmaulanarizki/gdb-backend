<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\TransactionController;

// Rute Terbuka
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Rute Terlindungi (Wajib Login)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/summary', [TransactionController::class, 'getSummary']);
    Route::post('/transactions', [TransactionController::class, 'store']);
    Route::post('/budget', [TransactionController::class, 'updateBudget']);
    Route::post('/emergency', [TransactionController::class, 'topupEmergency']);
    Route::post('/recurring', [TransactionController::class, 'addRecurring']);
    Route::get('/export', [TransactionController::class, 'exportCsv']);
    Route::delete('/recurring/{id}', [TransactionController::class, 'deleteRecurring']);
    Route::post('/goals', [TransactionController::class, 'addGoal']);
    Route::post('/goals/topup', [TransactionController::class, 'topupGoal']);
    Route::post('/kopi/seduh', [TransactionController::class, 'brewCoffee']);

    // Rute Test WhatsApp (REAL API INTEGRATION - MULTI TARGET & DYNAMIC USER)
    Route::post('/whatsapp/test', function (Request $request) {
        $number = $request->input('number');

        // MENGAMBIL NAMA USER DINAMIS
        // Jika frontend mengirim parameter 'user_name', gunakan itu. 
        // Jika tidak, otomatis ambil nama akun yang sedang login dari database.
        $userName = $request->input('user_name', $request->user() ? $request->user()->name : 'Pengguna GDB-PRO');

        if (!$number) {
            return response()->json(['message' => 'Nomor WhatsApp wajib diisi!'], 400);
        }

        // MASUKKAN TOKEN FONNTE KAMU DI SINI
        $token = 'NK66aZnVeG3mo5H5oJpo';

        try {
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'Authorization' => $token,
            ])->post('https://api.fonnte.com/send', [
                'target' => $number, // Fonnte otomatis memproses banyak nomor jika dipisah koma (,)

                // Pesan sekarang menggunakan variabel $userName secara dinamis
                'message' => "🚨 *GDB-PRO System Alert* 🚨\n\nHalo Keluarga $userName!\nIni adalah pesan otomatis dari sistem. Integrasi Notifikasi WhatsApp telah berhasil diaktifkan. 🤖💸",

                'countryCode' => '62',
                'delay' => '2', // Jeda 2 detik antar pesan agar tidak diblokir WA
            ]);

            if ($response->successful() && $response->json('status') === true) {
                return response()->json([
                    'message' => "PING BERHASIL! Cek HP kamu, pesan WhatsApp asli seharusnya sudah masuk ke target: $number."
                ], 200);
            } else {
                return response()->json([
                    'message' => "Gagal mengirim ke WA. Respons API: " . $response->body()
                ], 500);
            }
        } catch (\Exception $e) {
            return response()->json([
                'message' => "Terjadi kesalahan sistem HTTP: " . $e->getMessage()
            ], 500);
        }
    });
});
