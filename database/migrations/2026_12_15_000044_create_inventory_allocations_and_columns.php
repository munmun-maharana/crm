<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_items')) {
            Schema::table('inventory_items', function (Blueprint $table) {
                if (! Schema::hasColumn('inventory_items', 'allocated_customer_id')) {
                    $table->foreignId('allocated_customer_id')
                        ->nullable()
                        ->after('status')
                        ->constrained('customers')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('inventory_items', 'allocated_customer_name')) {
                    $table->string('allocated_customer_name', 160)->nullable()->after('allocated_customer_id');
                }
                if (! Schema::hasColumn('inventory_items', 'allocated_customer_phone')) {
                    $table->string('allocated_customer_phone', 40)->nullable()->after('allocated_customer_name');
                }
                if (! Schema::hasColumn('inventory_items', 'allocated_at')) {
                    $table->timestamp('allocated_at')->nullable()->after('allocated_customer_phone');
                }
            });
        }

        if (! Schema::hasTable('inventory_allocations')) {
            Schema::create('inventory_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('inventory_type_id')->constrained('inventory_types')->cascadeOnDelete();
                $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
                $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('customer_name', 160);
                $table->string('customer_phone', 40)->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('allocated_at')->useCurrent();
                $table->timestamps();

                $table->index(['customer_id', 'allocated_at']);
                $table->index(['inventory_type_id', 'inventory_item_id']);
            });
        }

        if (Schema::hasTable('menu_settings')) {
            $exists = DB::table('menu_settings')->where('key', 'inventory_allocation')->exists();
            if (! $exists) {
                $invOrder = DB::table('menu_settings')->where('key', 'inventory')->value('sort_order');
                $sortOrder = $invOrder ? ((int) $invOrder + 1) : ((int) DB::table('menu_settings')->max('sort_order') + 1);

                DB::table('menu_settings')->insert([
                    'key' => 'inventory_allocation',
                    'label' => 'Inventory Allocation',
                    'default_label' => 'Inventory Allocation',
                    'icon' => 'inventory',
                    'route' => 'inventory-allocations.index',
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('menu_settings')) {
            DB::table('menu_settings')->where('key', 'inventory_allocation')->delete();
        }

        Schema::dropIfExists('inventory_allocations');

        if (Schema::hasTable('inventory_items')) {
            Schema::table('inventory_items', function (Blueprint $table) {
                if (Schema::hasColumn('inventory_items', 'allocated_customer_id')) {
                    $table->dropConstrainedForeignId('allocated_customer_id');
                }
                foreach (['allocated_customer_name', 'allocated_customer_phone', 'allocated_at'] as $col) {
                    if (Schema::hasColumn('inventory_items', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
