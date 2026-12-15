<?php

namespace App\Http\Controllers;

use App\Models\CrmField;
use App\Models\Customer;
use App\Models\InventoryAllocation;
use App\Models\InventoryItem;
use App\Models\InventoryType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InventoryAllocationController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $customers = Customer::query()
            ->where('pipeline', 'call_crm')
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name ?: ('Customer #' . $c->id),
                'phone' => $c->phone ?: '',
                'label' => trim(($c->name ?: 'Customer #' . $c->id) . ($c->phone ? ' — ' . $c->phone : '')),
            ])
            ->values();

        $types = InventoryType::active()->ordered()->get();

        $categories = $types->map(function (InventoryType $type) {
            $fields = CrmField::inPipeline('inventory_' . $type->key)
                ->active()
                ->ordered()
                ->get();

            $availableItems = InventoryItem::query()
                ->where('inventory_type_id', $type->id)
                ->where('status', '!=', 'allocated')
                ->orderByDesc('id')
                ->get()
                ->map(fn (InventoryItem $item) => [
                    'id' => $item->id,
                    'label' => $item->displaySummary($fields),
                    'status' => $item->statusLabel(),
                ])
                ->values();

            return [
                'id' => $type->id,
                'name' => $type->name,
                'key' => $type->key,
                'items' => $availableItems,
            ];
        })->values();

        $allocations = InventoryAllocation::with(['customer', 'type', 'item', 'allocatedByUser'])
            ->latest('allocated_at')
            ->limit(50)
            ->get();

        return view('inventory_allocations.index', [
            'customers' => $customers,
            'categories' => $categories,
            'allocations' => $allocations,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $data = $request->validate([
            'customer_id' => [
                'required',
                'integer',
                Rule::exists('customers', 'id')->where('pipeline', 'call_crm'),
            ],
            'items' => ['required', 'array'],
            'items.*' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $selectedPairs = collect($data['items'] ?? [])
            ->map(fn ($itemId) => (int) $itemId)
            ->filter(fn ($itemId) => $itemId > 0);

        if ($selectedPairs->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Please select at least one inventory item to allocate.',
            ]);
        }

        $customer = Customer::where('pipeline', 'call_crm')->findOrFail((int) $data['customer_id']);
        $now = now();
        $allocatedCount = 0;

        DB::transaction(function () use ($selectedPairs, $customer, $data, $now, &$allocatedCount) {
            foreach ($selectedPairs as $typeId => $itemId) {
                $item = InventoryItem::where('id', $itemId)
                    ->where('inventory_type_id', (int) $typeId)
                    ->lockForUpdate()
                    ->first();

                if (! $item) {
                    throw ValidationException::withMessages([
                        'items' => 'One of the selected inventory items no longer belongs to that category.',
                    ]);
                }

                if (strtolower((string) $item->status) === 'allocated') {
                    throw ValidationException::withMessages([
                        'items' => "Item \"{$item->name}\" is already allocated.",
                    ]);
                }

                $item->update([
                    'status' => 'allocated',
                    'allocated_customer_id' => $customer->id,
                    'allocated_customer_name' => $customer->name,
                    'allocated_customer_phone' => $customer->phone,
                    'allocated_at' => $now,
                ]);

                InventoryAllocation::create([
                    'customer_id' => $customer->id,
                    'inventory_type_id' => $item->inventory_type_id,
                    'inventory_item_id' => $item->id,
                    'allocated_by' => Auth::id(),
                    'customer_name' => $customer->name ?: ('Customer #' . $customer->id),
                    'customer_phone' => $customer->phone,
                    'notes' => $data['notes'] ?? null,
                    'allocated_at' => $now,
                ]);

                $allocatedCount++;
            }
        });

        return redirect()
            ->route('inventory-allocations.index')
            ->with('status', "{$allocatedCount} inventory " . ($allocatedCount === 1 ? 'item' : 'items') . " allocated to {$customer->name}.");
    }

    public function release(Request $request, InventoryItem $inventory): RedirectResponse
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $inventory->update([
            'status' => 'in_stock',
            'allocated_customer_id' => null,
            'allocated_customer_name' => null,
            'allocated_customer_phone' => null,
            'allocated_at' => null,
        ]);

        return redirect()
            ->back()
            ->with('status', "Item \"{$inventory->name}\" released back to In Stock.");
    }
}
