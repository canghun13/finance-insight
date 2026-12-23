<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') return;
        if (DB::connection()->getDriverName() !== 'mysql') throw new RuntimeException('Unsupported database for sort key conversion.');
        $fields = ['revenue', 'operating', 'profit', 'revenue_growth', 'operating_growth', 'profit_growth', 'operating_margin', 'net_margin', 'roe', 'roa', 'debt_ratio', 'current_ratio'];
        $columns = array_map(fn ($field) => 'MODIFY `'.$field.'_sort` VARCHAR(132) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL', $fields);
        DB::statement('ALTER TABLE `quarterly_screener_values` '.implode(', ', $columns));
    }

    public function down(): void
    {
        throw new RuntimeException('Sort key column conversion requires a reviewed recovery procedure.');
    }
};
