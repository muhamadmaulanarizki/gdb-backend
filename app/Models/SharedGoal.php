<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SharedGoal extends Model
{
    use HasFactory;
    protected $fillable = ['user_id', 'nama_target', 'target_dana', 'terkumpul', 'is_achieved'];

    // TAMBAHKAN INI AGAR SELALU DIKIRIM SEBAGAI TRUE/FALSE
    protected function casts(): array
    {
        return [
            'is_achieved' => 'boolean',
        ];
    }
}
