<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add Inventory to menu_settings if not present
        if (Schema::hasTable('menu_settings')) {
            $exists = DB::table('menu_settings')->where('key', 'inventory')->exists();
            if (! $exists) {
                $productsOrder = DB::table('menu_settings')->where('key', 'products')->value('sort_order');
                $sortOrder = $productsOrder ? ((int) $productsOrder + 1) : ((int) DB::table('menu_settings')->max('sort_order') + 1);

                DB::table('menu_settings')->insert([
                    'key' => 'inventory',
                    'label' => 'Inventory',
                    'default_label' => 'Inventory',
                    'icon' => 'inventory',
                    'route' => 'inventory.index',
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // 2. Remove unused seeded default inventory types so Inventory starts empty
        if (Schema::hasTable('inventory_types') && Schema::hasTable('inventory_items')) {
            $usedTypeIds = DB::table('inventory_items')->distinct()->pluck('inventory_type_id')->all();
            DB::table('inventory_types')
                ->where('is_system', true)
                ->when(! empty($usedTypeIds), fn ($q) => $q->whereNotIn('id', $usedTypeIds))
                ->delete();

            DB::table('inventory_types')->where('is_system', true)->update(['is_system' => false]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('menu_settings')) {
            DB::table('menu_settings')->where('key', 'inventory')->delete();
        }
    }
};
