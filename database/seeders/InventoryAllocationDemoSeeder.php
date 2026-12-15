<?php

namespace Database\Seeders;

use App\Models\CrmField;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\InventoryType;
use Illuminate\Database\Seeder;

class InventoryAllocationDemoSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Ensure Call CRM has realistic searchable customers
        $demoCustomers = [
            ['name' => 'Rahul Sharma', 'phone' => '9876543210'],
            ['name' => 'Priya Patel', 'phone' => '9123456789'],
            ['name' => 'Amit Verma', 'phone' => '9988776655'],
        ];

        foreach ($demoCustomers as $c) {
            Customer::firstOrCreate(
                ['pipeline' => 'call_crm', 'phone' => $c['phone']],
                ['name' => $c['name'], 'status' => 'new']
            );
        }

        // 2. Ensure GPS, SIM, and Camera categories + dynamic fields + sample items exist
        $categories = [
            [
                'name' => 'GPS device',
                'key' => 'gps_device',
                'fields' => [
                    ['label' => 'Device Name', 'key' => 'name', 'type' => 'text', 'required' => true],
                    ['label' => 'IMEI / Code', 'key' => 'code', 'type' => 'text', 'required' => false],
                ],
                'items' => [
                    ['name' => 'Teltonika FMB920', 'code' => 'IMEI-861230001'],
                    ['name' => 'Concox GT06N', 'code' => 'IMEI-861230002'],
                ],
            ],
            [
                'name' => 'SIM',
                'key' => 'sim',
                'fields' => [
                    ['label' => 'SIM Operator', 'key' => 'name', 'type' => 'text', 'required' => true],
                    ['label' => 'SIM Number', 'key' => 'code', 'type' => 'text', 'required' => false],
                ],
                'items' => [
                    ['name' => 'Airtel M2M SIM', 'code' => '899100001122'],
                    ['name' => 'Jio IoT SIM', 'code' => '899100003344'],
                ],
            ],
            [
                'name' => 'Camera',
                'key' => 'camera',
                'fields' => [
                    ['label' => 'Camera Model', 'key' => 'name', 'type' => 'text', 'required' => true],
                    ['label' => 'Serial No', 'key' => 'code', 'type' => 'text', 'required' => false],
                ],
                'items' => [
                    ['name' => '70mai Dashcam A800S', 'code' => 'CAM-70MAI-001'],
                    ['name' => 'Hikvision Dual Cam', 'code' => 'CAM-HIK-002'],
                ],
            ],
        ];

        foreach ($categories as $idx => $cat) {
            $type = InventoryType::firstOrCreate(
                ['key' => $cat['key']],
                ['name' => $cat['name'], 'sort_order' => $idx + 1, 'is_active' => true, 'is_system' => false]
            );

            $pipeline = 'inventory_' . $type->key;
            if (CrmField::inPipeline($pipeline)->count() === 0) {
                foreach ($cat['fields'] as $fIdx => $f) {
                    CrmField::create([
                        'pipeline' => $pipeline,
                        'key' => $f['key'],
                        'label' => $f['label'],
                        'type' => $f['type'],
                        'required' => $f['required'],
                        'active' => true,
                        'in_form' => true,
                        'in_table' => true,
                        'sort_order' => $fIdx + 1,
                    ]);
                }
            }

            if ($type->items()->where('status', '!=', 'allocated')->count() === 0) {
                foreach ($cat['items'] as $it) {
                    InventoryItem::create([
                        'inventory_type_id' => $type->id,
                        'name' => $it['name'],
                        'code' => $it['code'],
                        'quantity' => 1,
                        'status' => 'in_stock',
                        'meta' => ['name' => $it['name'], 'code' => $it['code']],
                    ]);
                }
            }
        }
    }
}
