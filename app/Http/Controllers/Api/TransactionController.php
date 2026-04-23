<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\Setting;
use App\Models\EmergencyFund;
use App\Models\RecurringTransaction;
use App\Models\SharedGoal;
use Illuminate\Http\Request;
use Carbon\Carbon;

class TransactionController extends Controller
{
    /**
     * =========================================================================
     * BACKGROUND PROCESS: TAGIHAN RUTIN (AUTO-DEBET SYSTEM)
     * Mengecek dan memotong saldo secara otomatis sesuai tanggal jatuh tempo
     * =========================================================================
     */
    private function processRecurringBills($userId, $startDate, $endDate)
    {
        $recurrings = RecurringTransaction::where('user_id', $userId)->get();

        foreach ($recurrings as $rec) {
            // Validasi: Cek apakah tagihan ini sudah dibayar pada siklus bulan ini
            $exists = Transaction::where('user_id', $userId)
                ->where('kategori', 'tagihan')
                ->where('catatan', '[AUTO] ' . $rec->nama_tagihan)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->exists();

            // Eksekusi: Jika belum ada transaksi dan hari ini sudah melewati tanggal jatuh tempo
            if (!$exists && Carbon::now()->day >= $rec->tanggal_tagihan) {
                Transaction::create([
                    'user_id'     => $userId,
                    'kategori'    => 'tagihan',
                    'jumlah'      => $rec->jumlah,
                    'catatan'     => '[AUTO] ' . $rec->nama_tagihan,
                    'sumber_dana' => $rec->sumber_dana,
                    'pencatat'    => 'System'
                ]);
            }
        }
    }

    /**
     * =========================================================================
     * FUNGSI UTAMA: PERHITUNGAN DASHBOARD & PREDIKSI
     * Mengatur seluruh logika pengiriman data ke Frontend
     * =========================================================================
     */
    public function getSummary(Request $request)
    {
        $user = $request->user();

        // Fitur Time Travel (Offset Bulan)
        $offset = (int) $request->query('offset', 0);
        $tanggalGajian = 25;

        $targetDate = Carbon::now()->subMonths($offset);

        // Algoritma Penentuan Siklus (Tgl 25 bulan lalu s/d Tgl 24 bulan ini)
        if ($targetDate->day >= $tanggalGajian) {
            $startDate = Carbon::createFromDate($targetDate->year, $targetDate->month, $tanggalGajian)->startOfDay();
            $endDate = $startDate->copy()->addMonth()->subDay()->endOfDay();
        } else {
            $startDate = Carbon::createFromDate($targetDate->year, $targetDate->month, $tanggalGajian)->subMonth()->startOfDay();
            $endDate = Carbon::createFromDate($targetDate->year, $targetDate->month, $tanggalGajian - 1)->endOfDay();
        }

        // Rentang waktu bulan sebelumnya (Untuk perbandingan MoM)
        $prevStartDate = $startDate->copy()->subMonth();
        $prevEndDate = $endDate->copy()->subMonth();

        // Trigger tagihan otomatis HANYA jika melihat bulan berjalan
        if ($offset === 0) {
            $this->processRecurringBills($user->id, $startDate, $endDate);
        }

        // ---------------------------------------------------------------------
        // DATA KEUANGAN DASAR
        // ---------------------------------------------------------------------
        $pemasukan = Transaction::where('user_id', $user->id)
            ->where('kategori', 'pemasukan')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('jumlah');

        $pengeluaran = Transaction::where('user_id', $user->id)
            ->where('is_bekal', false)
            ->where('kategori', '!=', 'pemasukan')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('jumlah');

        $tabunganBekal = Transaction::where('user_id', $user->id)
            ->where('is_bekal', true)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('jumlah');

        // ---------------------------------------------------------------------
        // KOPI ANALYTICS & SMART ALARM
        // ---------------------------------------------------------------------
        $kopiBulanIni = Transaction::where('user_id', $user->id)
            ->where('kategori', 'kopi')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('jumlah');

        $kopiBulanLalu = Transaction::where('user_id', $user->id)
            ->where('kategori', 'kopi')
            ->whereBetween('created_at', [$prevStartDate, $prevEndDate])
            ->sum('jumlah');

        $alarmKopi = null;
        if ($offset === 0 && $kopiBulanLalu > 0 && $kopiBulanIni > $kopiBulanLalu) {
            $alarmKopi = "🚨 Perhatian: Jajan kopi bulan ini sudah melampaui total konsumsi bulan lalu!";
        }

        // ---------------------------------------------------------------------
        // MOM (Month-over-Month) INSIGHT
        // ---------------------------------------------------------------------
        $prevPengeluaran = Transaction::where('user_id', $user->id)
            ->where('is_bekal', false)
            ->where('kategori', '!=', 'pemasukan')
            ->whereBetween('created_at', [$prevStartDate, $prevEndDate])
            ->sum('jumlah');

        $momPercent = 0;
        if ($prevPengeluaran > 0) {
            $momPercent = (($pengeluaran - $prevPengeluaran) / $prevPengeluaran) * 100;
        }

        // ---------------------------------------------------------------------
        // PENGAMBILAN MASTER SETTINGS (FIX ANGKA PECAHAN DECIMAL)
        // ---------------------------------------------------------------------
        $budgetAwal = round((float) ($user->budget_awal ?? 0));
        $limitKopi = round((float) ($user->limit_kopi ?? 200000));
        $targetPensiun = round((float) ($user->target_pensiun ?? 1000000000));

        // Kalkulasi Total Dana Tersedia
        $totalBudgetBulanIni = $budgetAwal + $pemasukan;
        $sisaUang = $totalBudgetBulanIni - $pengeluaran;

        $daysInCycle = $startDate->diffInDays($endDate) + 1;

        if ($offset === 0) {
            $daysRemaining = Carbon::now()->diffInDays($endDate) + 1;
        } else {
            $daysRemaining = $daysInCycle;
        }

        $batasHarian = 0;
        if ($sisaUang > 0 && $offset === 0) {
            $batasHarian = $sisaUang / max(1, $daysRemaining);
        }

        // ---------------------------------------------------------------------
        // ALGORITMA PREDICTIVE LINE CHART (BURN-DOWN CHART)
        // ---------------------------------------------------------------------
        $chartTrend = [];
        $recommendation = "";
        $recStatus = "safe";

        $idealDailyDrop = $totalBudgetBulanIni / max(1, $daysInCycle);
        $currentDate = Carbon::now()->startOfDay();
        $daysElapsed = $startDate->diffInDays($currentDate) + 1;

        if ($offset > 0) {
            $daysElapsed = $daysInCycle;
        }

        $avgDailyExpense = 0;
        if ($daysElapsed > 0) {
            $avgDailyExpense = $pengeluaran / $daysElapsed;
        }

        // Ambil rekap data harian dari Database
        $dailyRaw = Transaction::where('user_id', $user->id)
            ->where('is_bekal', false)
            ->where('kategori', '!=', 'pemasukan')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('DATE(created_at) as date, SUM(jumlah) as total')
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        $runningActual = $totalBudgetBulanIni;
        $runningPrediksi = $sisaUang;

        // Pembuatan titik data untuk grafik
        for ($i = 0; $i < $daysInCycle; $i++) {
            $loopDate = $startDate->copy()->addDays($i);
            $dateStr = $loopDate->format('Y-m-d');

            $idealValue = $totalBudgetBulanIni - ($idealDailyDrop * $i);
            $actualValue = null;
            $predictionValue = null;

            if ($offset === 0 && $loopDate->greaterThan($currentDate)) {
                // Menghitung titik prediksi di masa depan
                $runningPrediksi -= $avgDailyExpense;
                $predictionValue = max(0, $runningPrediksi);
            } else {
                // Menghitung titik aktual di masa lalu/hari ini
                $expenseToday = isset($dailyRaw[$dateStr]) ? $dailyRaw[$dateStr]->total : 0;
                $runningActual -= $expenseToday;
                $actualValue = max(0, $runningActual);

                if ($offset === 0 && $loopDate->equalTo($currentDate)) {
                    $predictionValue = $actualValue;
                }
            }

            $chartTrend[] = [
                'tanggal'  => $loopDate->format('d/m'),
                'ideal'    => round(max(0, $idealValue)),
                'aktual'   => $actualValue !== null ? round($actualValue) : null,
                'prediksi' => $predictionValue !== null ? round($predictionValue) : null,
            ];
        }

        // Rekomendasi berdasarkan AI
        if ($offset === 0) {
            $safeDailyLimit = $totalBudgetBulanIni / max(1, $daysInCycle);
            if ($avgDailyExpense > $safeDailyLimit) {
                $recommendation = "Tren belanja terlalu tajam. Jika terus begini, budget akan habis sebelum gajian! Rem pengeluaranmu segera.";
                $recStatus = "danger";
            } else {
                $recommendation = "Manajemen keuanganmu sangat baik. Tren sisa uangmu berada di atas garis ideal keselamatan.";
                $recStatus = "safe";
            }
        }

        $emergency = EmergencyFund::firstOrCreate(
            ['user_id' => $user->id],
            ['target_dana' => 10000000, 'terkumpul' => 0]
        );

        // ---------------------------------------------------------------------
        // PENGEMBALIAN DATA KE FRONTEND BENTUK JSON
        // ---------------------------------------------------------------------
        return response()->json([
            'user_name'          => $user->name,
            'siklus_label'       => $startDate->format('d M') . ' - ' . $endDate->format('d M Y'),

            'budget_awal'        => $budgetAwal,
            'limit_kopi'         => $limitKopi,
            'target_pensiun'     => $targetPensiun,
            'whatsapp_number'    => $user->whatsapp_number,

            'kopi_bulan_ini'     => (float) $kopiBulanIni,
            'alarm_pemborosan'   => $alarmKopi,

            'pemasukan_tambahan' => (float) $pemasukan,
            'total_pengeluaran'  => (float) $pengeluaran,
            'sisa_uang'          => (float) $sisaUang,
            'total_tabungan'     => (float) $tabunganBekal,
            'batas_harian'       => (float) $batasHarian,

            'mom_percent'        => (float) abs($momPercent),
            'mom_status'         => $momPercent > 0 ? 'naik' : 'turun',

            'emergency'          => [
                'terkumpul' => (float) $emergency->terkumpul,
                'target'    => (float) $emergency->target_dana
            ],

            'recurrings'         => RecurringTransaction::where('user_id', $user->id)->get(),
            'goals'              => SharedGoal::where('user_id', $user->id)->get(),

            'history'            => Transaction::where('user_id', $user->id)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->orderBy('created_at', 'desc')
                ->take(50)
                ->get(),

            'chart_data'         => Transaction::where('user_id', $user->id)
                ->where('is_bekal', false)
                ->where('kategori', '!=', 'pemasukan')
                ->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('kategori as name, SUM(jumlah) as value')
                ->groupBy('kategori')
                ->get(),

            'chart_trend'        => $chartTrend,
            'recommendation'     => $recommendation,
            'rec_status'         => $recStatus
        ]);
    }

    /**
     * =========================================================================
     * STORE: PENCATATAN & NOTIFIKASI WHATSAPP OTOMATIS
     * =========================================================================
     */
    public function store(Request $request)
    {
        $val = $request->validate([
            'kategori'    => 'required',
            'jumlah'      => 'required|numeric',
            'catatan'     => 'nullable',
            'sumber_dana' => 'nullable',
            'is_bekal'    => 'nullable',
            'pencatat'    => 'required'
        ]);

        $user = $request->user();
        $val['user_id'] = $user->id;

        // Simpan transaksi
        Transaction::create($val);

        // =====================================================================
        // SMART ALERT WHATSAPP: BATAS HARIAN & LIMIT KOPI
        // =====================================================================
        if (!empty($user->whatsapp_number)) {

            // Logika Penentuan Siklus (Tgl 25 s/d 24) agar perhitungan akurat
            $tanggalGajian = 25;
            $hariIni = Carbon::now();

            if ($hariIni->day >= $tanggalGajian) {
                $startDate = Carbon::createFromDate($hariIni->year, $hariIni->month, $tanggalGajian)->startOfDay();
                $endDate = $startDate->copy()->addMonth()->subDay()->endOfDay();
            } else {
                $startDate = Carbon::createFromDate($hariIni->year, $hariIni->month, $tanggalGajian)->subMonth()->startOfDay();
                $endDate = Carbon::createFromDate($hariIni->year, $hariIni->month, $tanggalGajian - 1)->endOfDay();
            }

            // 1. HITUNG BATAS HARIAN (DOMPET KRITIS < 50RB)
            $pemasukan = Transaction::where('user_id', $user->id)
                ->where('kategori', 'pemasukan')
                ->whereBetween('created_at', [$startDate, $endDate])
                ->sum('jumlah');

            $pengeluaran = Transaction::where('user_id', $user->id)
                ->where('is_bekal', false)
                ->where('kategori', '!=', 'pemasukan')
                ->whereBetween('created_at', [$startDate, $endDate])
                ->sum('jumlah');

            $budgetAwal = $user->budget_awal ?? 0;
            $sisa = ($budgetAwal + $pemasukan) - $pengeluaran;

            $daysLeft = $hariIni->diffInDays($endDate) + 1;
            $batasHarian = $sisa > 0 ? $sisa / max(1, $daysLeft) : 0;

            // Trigger Peringatan Batas Harian < 50.000
            // Syarat: Transaksi saat ini adalah PENGELUARAN, batas harian < 50k, dan masih ada sisa uang
            if ($batasHarian < 50000 && $sisa > 0 && $val['kategori'] !== 'pemasukan') {
                $msgDompet = "📉 *DOMPET KRITIS (SISA < 50RB/HARI)* 📉\n\nHalo Keluarga {$user->name},\nBaru saja tercatat pengeluaran: *Rp " . number_format($val['jumlah'], 0, ',', '.') . "*.\n\nSisa uang Rp " . number_format($sisa, 0, ',', '.') . " dibagi {$daysLeft} hari s/d gajian, jatah harianmu sekarang hanya:\n*👉 Rp " . number_format($batasHarian, 0, ',', '.') . " / hari*\n\nMohon sangat berhemat ya! 🙏";
                $this->sendWhatsAppAlert($user->whatsapp_number, $msgDompet);
            }

            // 2. HITUNG LIMIT KOPI (KHUSUS KATEGORI KOPI)
            if ($val['kategori'] === 'kopi') {
                $totalKopi = Transaction::where('user_id', $user->id)
                    ->where('kategori', 'kopi')
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->sum('jumlah');

                $limitKopi = ($user->limit_kopi > 0) ? $user->limit_kopi : 1;
                $persen = ($totalKopi / $limitKopi) * 100;

                // Hitung persentase sebelum transaksi ini ditambah (agar WA tidak dikirim berulang kali)
                $totalSblm = $totalKopi - $val['jumlah'];
                $persenSblm = ($totalSblm / $limitKopi) * 100;

                if ($persen >= 100 && $persenSblm < 100) {
                    $msgKopi = "🚨 *LIMIT KOPI JEBOL* 🚨\n\nHalo Keluarga {$user->name}, jajan kopi sudah nembus limit Rp " . number_format($limitKopi, 0, ',', '.') . "!\nTotal saat ini: *Rp " . number_format($totalKopi, 0, ',', '.') . "*.";
                    $this->sendWhatsAppAlert($user->whatsapp_number, $msgKopi);
                } else if ($persen >= 80 && $persenSblm < 80) {
                    $msgKopi = "⚠️ *WARNING KOPI (MENDEKATI LIMIT)* ⚠️\n\nHalo Keluarga {$user->name}, jajan kopi hampir limit. Terpakai: *Rp " . number_format($totalKopi, 0, ',', '.') . "* dari limit Rp " . number_format($limitKopi, 0, ',', '.') . ".";
                    $this->sendWhatsAppAlert($user->whatsapp_number, $msgKopi);
                }
            }
        }
        // =====================================================================

        return response()->json(['message' => 'Transaksi berhasil dicatat dengan aman']);
    }

    public function brewCoffee(Request $request)
    {
        $user = $request->user();

        $biayaJajan = 16000;
        $biayaSeduh = 3000;
        $selisih = $biayaJajan - $biayaSeduh; // Uang yang diselamatkan

        // Catat pengeluaran modal seduh kopi di rumah
        Transaction::create([
            'user_id'     => $user->id,
            'kategori'    => 'kopi',
            'jumlah'      => $biayaSeduh,
            'catatan'     => 'Seduh Kopi Sendiri di Rumah',
            'sumber_dana' => 'tunai',
            'pencatat'    => 'System'
        ]);

        // Prioritas 1: Masukkan uang hasil hemat ke Target Impian
        $goal = SharedGoal::where('user_id', $user->id)->where('is_achieved', false)->first();

        if ($goal) {
            $goal->increment('terkumpul', $selisih);

            if ($goal->terkumpul >= $goal->target_dana) {
                $goal->update(['is_achieved' => true]);
            }

            Transaction::create([
                'user_id'     => $user->id,
                'kategori'    => 'tabungan',
                'jumlah'      => $selisih,
                'catatan'     => 'Hemat Kopi (Masuk ke ' . $goal->nama_target . ')',
                'sumber_dana' => 'tunai',
                'pencatat'    => 'System'
            ]);

            return response()->json(['message' => "Hebat! Rp 13.000 berhasil diselamatkan ke target " . $goal->nama_target]);
        } else {
            // Prioritas 2: Jika tidak ada target, masukkan ke Dana Darurat
            $fund = EmergencyFund::firstOrCreate(['user_id' => $user->id]);
            $fund->increment('terkumpul', $selisih);

            Transaction::create([
                'user_id'     => $user->id,
                'kategori'    => 'darurat',
                'jumlah'      => $selisih,
                'catatan'     => 'Hemat Kopi (Masuk Dana Darurat)',
                'sumber_dana' => 'tunai',
                'pencatat'    => 'System'
            ]);

            return response()->json(['message' => 'Luar Biasa! Rp 13.000 masuk ke tabungan Dana Darurat']);
        }
    }

    public function exportCsv(Request $request)
    {
        $headers = [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => 'attachment; filename="Laporan_Keluarga_GDB.csv"'
        ];

        return response()->stream(function () use ($request) {
            $file = fopen('php://output', 'w');

            // Kolom Header Excel
            fputcsv($file, [
                'Tanggal',
                'Pencatat',
                'Kategori',
                'Catatan',
                'Nominal',
                'Status'
            ]);

            $data = Transaction::where('user_id', $request->user()->id)->orderBy('created_at', 'desc')->get();

            foreach ($data as $t) {
                $status = 'Pengeluaran';
                if ($t->kategori === 'pemasukan') {
                    $status = 'Pemasukan';
                } elseif ($t->is_bekal) {
                    $status = 'Tabungan Bekal';
                }

                fputcsv($file, [
                    $t->created_at,
                    $t->pencatat,
                    $t->kategori,
                    $t->catatan,
                    $t->jumlah,
                    $status
                ]);
            }

            fclose($file);
        }, 200, $headers);
    }

    public function updateBudget(Request $request)
    {
        try {
            $user = $request->user();

            // FIX: Tambahkan round() agar nilai decimal dari JS dibulatkan sempurna sebelum masuk MySQL
            $user->budget_awal = round((float) $request->input('budget')) ?: ($user->budget_awal ?: 0);
            $user->limit_kopi = round((float) $request->input('limit_kopi')) ?: ($user->limit_kopi ?: 0);
            $user->target_pensiun = round((float) $request->input('target_pensiun')) ?: ($user->target_pensiun ?: 0);

            if ($request->has('whatsapp_number')) {
                $user->whatsapp_number = $request->input('whatsapp_number');
            }

            $user->save();

            return response()->json(['message' => 'Konfigurasi Master berhasil dikunci di Database!']);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'CRASH DI BACKEND: ' . $e->getMessage() . ' (Baris: ' . $e->getLine() . ')'
            ], 500);
        }
    }

    public function topupEmergency(Request $request)
    {
        $val = $request->validate(['jumlah' => 'required|numeric']);

        $fund = EmergencyFund::firstOrCreate(['user_id' => $request->user()->id]);
        $fund->increment('terkumpul', $val['jumlah']);

        Transaction::create([
            'user_id'     => $request->user()->id,
            'kategori'    => 'darurat',
            'jumlah'      => $val['jumlah'],
            'catatan'     => 'Top Up Manual Dana Darurat',
            'sumber_dana' => 'rekening',
            'pencatat'    => 'System'
        ]);

        return response()->json(['message' => 'Dana Darurat Berhasil Ditambah']);
    }

    public function addRecurring(Request $request)
    {
        $val = $request->validate([
            'nama_tagihan'    => 'required',
            'jumlah'          => 'required|numeric',
            'tanggal_tagihan' => 'required|numeric',
            'sumber_dana'     => 'required'
        ]);

        $val['user_id'] = $request->user()->id;
        RecurringTransaction::create($val);

        return response()->json(['message' => 'Tagihan Rutin Berhasil Disimpan']);
    }

    public function deleteRecurring($id, Request $request)
    {
        RecurringTransaction::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Tagihan Rutin Dihapus Dari Sistem']);
    }

    public function addGoal(Request $request)
    {
        $val = $request->validate([
            'nama_target' => 'required',
            'target_dana' => 'required|numeric'
        ]);

        $val['user_id'] = $request->user()->id;
        SharedGoal::create($val);

        return response()->json(['message' => 'Target Impian Baru Dibuat']);
    }

    public function topupGoal(Request $request)
    {
        $val = $request->validate([
            'id'     => 'required|numeric',
            'jumlah' => 'required|numeric'
        ]);

        $goal = SharedGoal::where('user_id', $request->user()->id)->findOrFail($val['id']);
        $goal->increment('terkumpul', $val['jumlah']);

        if ($goal->terkumpul >= $goal->target_dana) {
            $goal->update(['is_achieved' => true]);
        }

        Transaction::create([
            'user_id'     => $request->user()->id,
            'kategori'    => 'tabungan',
            'jumlah'      => $val['jumlah'],
            'catatan'     => 'Nabung Target: ' . $goal->nama_target,
            'sumber_dana' => 'rekening',
            'pencatat'    => 'System'
        ]);

        return response()->json(['message' => 'Saldo Target Berhasil Ditambah']);
    }

    private function sendWhatsAppAlert($number, $message)
    {
        if (!$number) return;

        $token = 'NK66aZnVeG3mo5H5oJpo';

        try {
            \Illuminate\Support\Facades\Http::withHeaders([
                'Authorization' => $token,
            ])->post('https://api.fonnte.com/send', [
                'target' => $number,
                'message' => $message,
                'countryCode' => '62',
                'delay' => '2'
            ]);
        } catch (\Exception $e) {
            // Biarkan gagal tanpa mengganggu database
        }
    }
}
