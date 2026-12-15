<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PosCustomer extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'pos_customers';

    protected $fillable = [
        'business_id',
        'full_name',
        'mobile_code',
        'mobile_number',
        'email',
        'dob',
        'company',
        'address',
        'id_type',
        'id_number',
        'id_front_path',
        'id_front_url',
        'id_back_path',
        'id_back_url',
        'manage_balance',
        'balance',
        'balance_limit',
        'hide_receipt_balance',
        'assigned_to_id',
        'assigned_to_name',
        'created_by',
        'is_deleted',
    ];

    protected $casts = [
        'manage_balance' => 'boolean',
        'balance' => 'float',
        'balance_limit' => 'float',
        'hide_receipt_balance' => 'boolean',
        'is_deleted' => 'boolean',
    ];
}
