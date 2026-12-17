<?php

namespace App\Http\Controllers;

use App\Models\CrmField;
use App\Models\Customer;
use App\Models\InventoryAllocation;
use App\Models\InventoryItem;
use App\Models\InventoryType;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $types = InventoryType::active()->ordered()->get();

        $activeType = null;
        if ($types->isNotEmpty()) {
            $requestedId = (int) $request->query('type', 0);
            $activeType = $requestedId > 0
                ? ($types->firstWhere('id', $requestedId) ?? $types->first())
                : $types->first();
        }

        $formFields = collect();
        $tableFields = collect();
        $items = collect();
        $search = trim((string) $request->query('q', ''));

        if ($activeType) {
            $pipeline = 'inventory_' . $activeType->key;
            $allFields = CrmField::inPipeline($pipeline)->active()->ordered()->get();
            $formFields = $allFields->where('in_form', true)->values();
            $tableFields = $allFields->where('in_table', true)->values();

            $query = InventoryItem::with('allocatedCustomer')->where('inventory_type_id', $activeType->id);

            if ($search !== '') {
                $like = '%' . $search . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('notes', 'like', $like)
                        ->orWhere('allocated_customer_name', 'like', $like)
                        ->orWhere('allocated_customer_phone', 'like', $like)
                        ->orWhere('meta', 'like', $like);
                });
            }

            $items = $query->orderByDesc('id')->get();
        }

        $staffUsers = User::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(function (User $u) {
                $roleLabel = User::ROLES[$u->role] ?? ucfirst((string) $u->role);
                return [
                    'uid' => 'user:' . $u->id,
                    'id' => $u->id,
                    'kind' => 'user',
                    'name' => $u->name,
                    'phone' => '',
                    'role' => $roleLabel,
                    'label' => $u->name . ' (' . $roleLabel . ')',
                ];
            })
            ->values();

        return view('inventory.index', [
            'types' => $types,
            'activeType' => $activeType,
            'formFields' => $formFields,
            'tableFields' => $tableFields,
            'items' => $items,
            'search' => $search,
            'customers' => $staffUsers,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $typeId = (int) $request->input('inventory_type_id');
        $type = InventoryType::findOrFail($typeId);

        $formFields = CrmField::inPipeline('inventory_' . $type->key)
            ->active()
            ->where('in_form', true)
            ->ordered()
            ->get();

        $rules = array_merge($this->buildValidationRules($formFields), [
            'status' => ['nullable', 'string', Rule::in(array_keys(InventoryItem::STATUSES))],
            'allocated_customer_id' => ['nullable', 'string', 'max:60'],
        ]);

        $validated = $request->validate($rules);
        $submitted = $validated['fields'] ?? [];

        [$core, $meta] = $this->extractCoreAndMeta($type, $formFields, $submitted);
        $allocation = $this->resolveAllocationAndStatus(
            $validated['status'] ?? $core['status'],
            $validated['allocated_customer_id'] ?? null
        );

        $item = InventoryItem::create([
            'inventory_type_id' => $type->id,
            'name' => $core['name'],
            'code' => $core['code'],
            'quantity' => $core['quantity'],
            'status' => $allocation['status'],
            'allocated_customer_id' => $allocation['allocated_customer_id'],
            'allocated_customer_name' => $allocation['allocated_customer_name'],
            'allocated_customer_phone' => $allocation['allocated_customer_phone'],
            'allocated_at' => $allocation['allocated_at'],
            'held_by_user_id' => $allocation['held_by_user_id'],
            'assigned_to_name' => $allocation['assigned_to_name'],
            'notes' => $core['notes'],
            'meta' => $meta,
        ]);

        if ($allocation['allocated_customer_id']) {
            InventoryAllocation::create([
                'customer_id' => $allocation['allocated_customer_id'],
                'inventory_type_id' => $type->id,
                'inventory_item_id' => $item->id,
                'allocated_by' => Auth::id(),
                'customer_name' => $allocation['allocated_customer_name'] ?: ('Customer #' . $allocation['allocated_customer_id']),
                'customer_phone' => $allocation['allocated_customer_phone'],
                'allocated_at' => $allocation['allocated_at'],
            ]);
        }

        return redirect()
            ->route('inventory.index', ['type' => $type->id])
            ->with('status', $type->name . ' item added.');
    }

    public function update(Request $request, InventoryItem $inventory): RedirectResponse
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $type = $inventory->type()->firstOrFail();

        $formFields = CrmField::inPipeline('inventory_' . $type->key)
            ->active()
            ->where('in_form', true)
            ->ordered()
            ->get();

        $rules = array_merge($this->buildValidationRules($formFields), [
            'status' => ['nullable', 'string', Rule::in(array_keys(InventoryItem::STATUSES))],
            'allocated_customer_id' => ['nullable', 'string', 'max:60'],
        ]);

        $validated = $request->validate($rules);
        $submitted = $validated['fields'] ?? [];

        [$core, $meta] = $this->extractCoreAndMeta(
            $type,
            $formFields,
            $submitted,
            is_array($inventory->meta) ? $inventory->meta : [],
            $inventory->status ?: 'in_stock'
        );

        $prevCustomerId = $inventory->allocated_customer_id;
        $allocation = $this->resolveAllocationAndStatus(
            $validated['status'] ?? $core['status'],
            $validated['allocated_customer_id'] ?? null,
            $inventory->allocated_at
        );

        $inventory->update([
            'name' => $core['name'],
            'code' => $core['code'],
            'quantity' => $core['quantity'],
            'status' => $allocation['status'],
            'allocated_customer_id' => $allocation['allocated_customer_id'],
            'allocated_customer_name' => $allocation['allocated_customer_name'],
            'allocated_customer_phone' => $allocation['allocated_customer_phone'],
            'allocated_at' => $allocation['allocated_at'],
            'held_by_user_id' => $allocation['held_by_user_id'],
            'assigned_to_name' => $allocation['assigned_to_name'],
            'notes' => $core['notes'],
            'meta' => $meta,
        ]);

        if ($allocation['allocated_customer_id'] && (int) $allocation['allocated_customer_id'] !== (int) $prevCustomerId) {
            InventoryAllocation::create([
                'customer_id' => $allocation['allocated_customer_id'],
                'inventory_type_id' => $type->id,
                'inventory_item_id' => $inventory->id,
                'allocated_by' => Auth::id(),
                'customer_name' => $allocation['allocated_customer_name'] ?: ('Customer #' . $allocation['allocated_customer_id']),
                'customer_phone' => $allocation['allocated_customer_phone'],
                'allocated_at' => $allocation['allocated_at'],
            ]);
        }

        return redirect()
            ->route('inventory.index', ['type' => $type->id])
            ->with('status', $type->name . ' item updated.');
    }

    /**
     * Resolve status and Call CRM customer allocation fields consistently.
     *
     * @return array<string, mixed>
     */
    private function resolveAllocationAndStatus(string $status, mixed $targetValue, mixed $existingAllocatedAt = null): array
    {
        $raw = trim((string) ($targetValue ?? ''));

        if (str_starts_with($raw, 'user:')) {
            $userId = (int) substr($raw, 5);
            $user = User::find($userId);
            if ($user) {
                $roleLabel = User::ROLES[$user->role] ?? ucfirst((string) $user->role);
                $finalStatus = ($status === '' || $status === 'in_stock') ? 'allocated' : $status;

                return [
                    'status' => $finalStatus,
                    'allocated_customer_id' => null,
                    'allocated_customer_name' => $user->name,
                    'allocated_customer_phone' => $roleLabel,
                    'allocated_at' => $existingAllocatedAt ?: now(),
                    'held_by_user_id' => $user->id,
                    'assigned_to_name' => $user->name,
                ];
            }
        }

        $custId = str_starts_with($raw, 'customer:')
            ? (int) substr($raw, 9)
            : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null);

        if ($custId) {
            $customer = Customer::where('pipeline', 'call_crm')->find($custId);
            if ($customer) {
                $finalStatus = ($status === '' || $status === 'in_stock') ? 'allocated' : $status;

                return [
                    'status' => $finalStatus,
                    'allocated_customer_id' => $customer->id,
                    'allocated_customer_name' => $customer->name ?: ('Customer #' . $customer->id),
                    'allocated_customer_phone' => $customer->phone,
                    'allocated_at' => $existingAllocatedAt ?: now(),
                    'held_by_user_id' => null,
                    'assigned_to_name' => null,
                ];
            }
        }

        return [
            'status' => $status !== '' ? $status : 'in_stock',
            'allocated_customer_id' => null,
            'allocated_customer_name' => null,
            'allocated_customer_phone' => null,
            'allocated_at' => null,
            'held_by_user_id' => null,
            'assigned_to_name' => null,
        ];
    }

    public function destroy(Request $request, InventoryItem $inventory): RedirectResponse
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $typeId = $inventory->inventory_type_id;
        $inventory->delete();

        return redirect()
            ->route('inventory.index', ['type' => $typeId])
            ->with('status', 'Inventory item deleted.');
    }

    public function bulkAllocate(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canAccessInventory(), 403);

        $data = $request->validate([
            'inventory_type_id' => ['nullable', 'integer'],
            'customer_id' => ['required', 'string', 'max:60'],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer', 'exists:inventory_items,id'],
        ]);

        $allocation = $this->resolveAllocationAndStatus('allocated', $data['customer_id']);
        if (! $allocation['allocated_customer_id'] && ! $allocation['held_by_user_id']) {
            return redirect()->back()->withErrors(['customer_id' => 'Please select a valid customer or staff user.']);
        }

        $itemIds = collect($data['item_ids'])->map(fn ($id) => (int) $id)->unique()->values();
        $now = now();
        $count = 0;

        \Illuminate\Support\Facades\DB::transaction(function () use ($itemIds, $allocation, $now, &$count) {
            $items = InventoryItem::whereIn('id', $itemIds)->lockForUpdate()->get();
            foreach ($items as $item) {
                $item->update([
                    'status' => 'allocated',
                    'allocated_customer_id' => $allocation['allocated_customer_id'],
                    'allocated_customer_name' => $allocation['allocated_customer_name'],
                    'allocated_customer_phone' => $allocation['allocated_customer_phone'],
                    'allocated_at' => $now,
                    'held_by_user_id' => $allocation['held_by_user_id'],
                    'assigned_to_name' => $allocation['assigned_to_name'],
                ]);

                if ($allocation['allocated_customer_id']) {
                    InventoryAllocation::create([
                        'customer_id' => $allocation['allocated_customer_id'],
                        'inventory_type_id' => $item->inventory_type_id,
                        'inventory_item_id' => $item->id,
                        'allocated_by' => Auth::id(),
                        'customer_name' => $allocation['allocated_customer_name'],
                        'customer_phone' => $allocation['allocated_customer_phone'],
                        'allocated_at' => $now,
                    ]);
                }

                $count++;
            }
        });

        $redirectParams = ! empty($data['inventory_type_id'])
            ? ['type' => (int) $data['inventory_type_id']]
            : [];

        return redirect()
            ->route('inventory.index', $redirectParams)
            ->with('status', "{$count} " . ($count === 1 ? 'item' : 'items') . " allocated to {$allocation['allocated_customer_name']}.");
    }

    /**
     * Separate core table columns from dynamic JSON meta values.
     *
     * @param  \Illuminate\Support\Collection<int, CrmField>  $formFields
     * @param  array<string, mixed>  $submitted
     * @param  array<string, mixed>  $existingMeta
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function extractCoreAndMeta(
        InventoryType $type,
        $formFields,
        array $submitted,
        array $existingMeta = [],
        string $defaultStatus = 'in_stock'
    ): array {
        $meta = $existingMeta;
        $firstNonEmpty = null;

        foreach ($formFields as $field) {
            $key = $field->key;
            $val = $submitted[$key] ?? null;
            if (is_string($val)) {
                $val = trim($val);
                if ($val === '') {
                    $val = null;
                }
            }

            $meta[$key] = $val;

            if ($firstNonEmpty === null && $val !== null && $val !== '') {
                $firstNonEmpty = (string) $val;
            }
        }

        $coreName = $meta['name'] ?? $firstNonEmpty ?? ($type->name . ' Item');
        $coreCode = isset($meta['code']) ? (string) $meta['code'] : null;
        $coreQty = isset($meta['quantity']) && is_numeric($meta['quantity'])
            ? max(0, (int) $meta['quantity'])
            : 1;
        $coreStatus = isset($meta['status']) && $meta['status'] !== ''
            ? (string) $meta['status']
            : $defaultStatus;
        $coreNotes = isset($meta['notes']) ? (string) $meta['notes'] : null;

        return [[
            'name' => mb_substr((string) $coreName, 0, 160),
            'code' => $coreCode !== null ? mb_substr($coreCode, 0, 120) : null,
            'quantity' => $coreQty,
            'status' => mb_substr($coreStatus, 0, 30),
            'notes' => $coreNotes,
        ], $meta];
    }

    /**
     * Build Laravel validation rules for dynamic inventory form fields.
     *
     * @param  \Illuminate\Support\Collection<int, CrmField>  $formFields
     * @return array<string, array<int, string|\Illuminate\Validation\Rules\In>>
     */
    private function buildValidationRules($formFields): array
    {
        $rules = [];
        foreach ($formFields as $field) {
            $fieldRules = [$field->required ? 'required' : 'nullable'];
            switch ($field->type) {
                case 'number':
                    $fieldRules[] = 'numeric';
                    break;
                case 'email':
                    $fieldRules[] = 'email';
                    $fieldRules[] = 'max:190';
                    break;
                case 'date':
                    $fieldRules[] = 'date';
                    break;
                case 'select':
                    if (is_array($field->options) && count($field->options) > 0) {
                        $fieldRules[] = \Illuminate\Validation\Rule::in($field->options);
                    } else {
                        $fieldRules[] = 'string';
                    }
                    break;
                default:
                    $fieldRules[] = 'string';
                    $fieldRules[] = 'max:2000';
                    break;
            }
            $rules['fields.' . $field->key] = $fieldRules;
        }

        return $rules;
    }
}
