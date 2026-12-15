<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class InventoryItem extends Model
{
    public const STATUSES = [
        'in_stock' => 'In stock',
        'allocated' => 'Allocated',
        'assigned' => 'Assigned',
        'damaged' => 'Damaged',
        'repair' => 'Repair',
    ];

    protected $fillable = [
        'inventory_type_id',
        'name',
        'code',
        'quantity',
        'status',
        'allocated_customer_id',
        'allocated_customer_name',
        'allocated_customer_phone',
        'allocated_at',
        'held_by_user_id',
        'assigned_to_name',
        'notes',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'quantity' => 'integer',
            'allocated_at' => 'datetime',
        ];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(InventoryType::class, 'inventory_type_id');
    }

    public function allocatedCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'allocated_customer_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(InventoryAllocation::class, 'inventory_item_id')->latest('allocated_at');
    }

    public function heldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'held_by_user_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(InventoryItemHistory::class)->latest();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function recordHistory(string $action, string $title, ?string $body = null, ?array $changes = null): void
    {
        $this->histories()->create([
            'user_id' => Auth::id(),
            'action' => $action,
            'title' => $title,
            'body' => $body,
            'changes' => $changes,
        ]);
    }

    public function fieldValue(string $key): mixed
    {
        $metaVal = data_get($this->meta, $key);
        if ($metaVal !== null && $metaVal !== '') {
            return $metaVal;
        }

        if (in_array($key, ['name', 'code', 'quantity', 'status', 'notes'], true)) {
            return $this->{$key};
        }

        return null;
    }

    /**
     * Build a human-readable summary label for searchable dropdowns.
     *
     * @param  iterable<int, CrmField>|null  $fields
     */
    public function displaySummary(?iterable $fields = null): string
    {
        $parts = [];
        if ($fields) {
            foreach ($fields as $field) {
                $val = $this->fieldValue($field->key);
                if ($val !== null && $val !== '') {
                    $parts[] = $field->label . ': ' . $val;
                }
                if (count($parts) >= 3) {
                    break;
                }
            }
        }

        if (empty($parts)) {
            if (! empty($this->name)) {
                $parts[] = $this->name;
            }
            if (! empty($this->code)) {
                $parts[] = $this->code;
            }
        }

        return ! empty($parts) ? implode(' · ', $parts) : ('Item #' . $this->id);
    }

    public function displayValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($field) {
            'inventory_type_id' => InventoryType::find($value)?->name ?? (string) $value,
            'status' => self::STATUSES[$value] ?? (string) $value,
            'held_by_user_id' => User::find($value)?->name ?? (string) $value,
            default => (string) $value,
        };
    }

    public function diffChanges(array $before, array $after): array
    {
        $fields = [
            'inventory_type_id' => 'Type',
            'name' => 'Name',
            'code' => 'Code',
            'quantity' => 'Quantity',
            'status' => 'Status',
            'held_by_user_id' => 'Stock with',
            'assigned_to_name' => 'Assigned to',
            'notes' => 'Notes',
        ];

        $changes = [];
        foreach ($fields as $key => $label) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ((string) ($old ?? '') === (string) ($new ?? '')) {
                continue;
            }
            $changes[] = [
                'field' => $key,
                'label' => $label,
                'from' => $this->displayValue($key, $old),
                'to' => $this->displayValue($key, $new),
            ];
        }

        return $changes;
    }
}
