<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PostalCode extends Model
{
    protected $fillable = [
        'postal_code',
        'sepomex_settlement_id',
        'neighborhood',
        'settlement_type',
        'municipality',
        'city',
        'state_code',
        'state_name',
        'sepomex_state_id',
        'zone',
    ];
}
