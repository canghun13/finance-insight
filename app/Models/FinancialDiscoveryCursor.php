<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialDiscoveryCursor extends Model
{
    protected $table = 'financial_discovery_cursors';
    protected $primaryKey = 'detail_type';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = ['detail_type'];
}
