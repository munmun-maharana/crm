<?php

namespace App\Http\Controllers;

use App\Models\CrmField;
use App\Models\InventoryItem;
use App\Models\InventoryType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return view('inventory.index', [
            'types' => $types,
            'activeType' => $activeType,
            'formFields' => $formFields,
            'tableFields' => $tableFields,
            'items' => $items,
            'search' => $search,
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

        $validated = $request->validate($this->buildValidationRules($formFields));
        $submitted = $validated['fields'] ?? [];

        [$core, $meta] = $this->extractCoreAndMeta($type, $formFields, $submitted);

        InventoryItem::create([
            'inventory_type_id' => $type->id,
            'name' => $core['name'],
            'code' => $core['code'],
            'quantity' => $core['quantity'],
            'status' => $core['status'],
            'notes' => $core['notes'],
            'meta' => $meta,
        ]);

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

        $validated = $request->validate($this->buildValidationRules($formFields));
        $submitted = $validated['fields'] ?? [];

        [$core, $meta] = $this->extractCoreAndMeta(
            $type,
            $formFields,
            $submitted,
            is_array($inventory->meta) ? $inventory->meta : [],
            $inventory->status ?: 'in_stock'
        );

        $inventory->update([
            'name' => $core['name'],
            'code' => $core['code'],
            'quantity' => $core['quantity'],
            'status' => $core['status'],
            'notes' => $core['notes'],
            'meta' => $meta,
        ]);

        return redirect()
            ->route('inventory.index', ['type' => $type->id])
            ->with('status', $type->name . ' item updated.');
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
