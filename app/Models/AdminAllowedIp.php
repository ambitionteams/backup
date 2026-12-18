<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminAllowedIp extends Model
{
    protected $fillable = [
        'cidr',
        'label',
        'added_by',
    ];
}
