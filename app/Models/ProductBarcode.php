<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProductBarcode extends Model
{
    use HasUuids;

    protected $table = 'product_barcodes';

    protected $fillable = [
        'product_id',
        'business_id',
        'barcode',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];
}
