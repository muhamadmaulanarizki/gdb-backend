<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmergencyFund extends Model
{
    protected $fillable = ['user_id', 'target_dana', 'terkumpul'];
}
