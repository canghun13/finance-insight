<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['corp_code', 'stock_code', 'corp_name', 'corp_eng_name', 'modify_date', 'is_active'])]
class Company extends Model
{
    protected function casts(): array
    {
        return [
            'modify_date' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
