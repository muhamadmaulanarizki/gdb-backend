<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    // Pastikan ini ada agar Laravel mengizinkan datanya diisi
    protected $fillable = ['user_id', 'kategori', 'jumlah', 'catatan', 'sumber_dana', 'is_bekal', 'pencatat'];
}
