@extends('layouts.app')

@section('title', 'Inventory')
@section('page-title', 'Inventory')

@section('content')
@php
    $isAdmin = auth()->user()?->isAdmin();
    $customersList = $customers ?? collect();
    $itemPayloads = $items->mapWithKeys(function ($item) use ($formFields) {
        $vals = [];
        foreach ($formFields as $f) {
            $vals[$f->key] = $item->fieldValue($f->key) ?? '';
        }
        $allocName = $item->allocated_customer_name ?: $item->allocatedCustomer?->name;
        $allocPhone = $item->allocated_customer_phone ?: $item->allocatedCustomer?->phone;
        $vals['_status'] = $item->status ?: 'in_stock';
        if ($item->allocated_customer_id) {
            $vals['_customer_id'] = 'customer:' . $item->allocated_customer_id;
            $vals['_customer_label'] = $allocName ? trim($allocName . ($allocPhone ? ' — ' . $allocPhone : '')) : '';
        } elseif ($item->held_by_user_id) {
            $vals['_customer_id'] = 'user:' . $item->held_by_user_id;
            $vals['_customer_label'] = trim(($allocName ?: $item->assigned_to_name ?: '') . ($allocPhone ? ' (' . $allocPhone . ')' : ''));
        } else {
            $vals['_customer_id'] = '';
            $vals['_customer_label'] = '';
        }
        return [$item->id => $vals];
    });
    $defaultFormValues = [];
    foreach ($formFields as $f) {
        if ($f->type === 'select' && $f->auto_select && is_array($f->options) && count($f->options) > 0) {
            $defaultFormValues[$f->key] = $f->options[0];
        } else {
            $defaultFormValues[$f->key] = '';
        }
    }
@endphp

<div class="space-y-4"
     x-data="{
        modalOpen: false,
        modalMode: 'add',
        editAction: '',
        formValues: @js($defaultFormValues),
        defaults: @js($defaultFormValues),
        itemsData: @js($itemPayloads),
        customers: @js($customersList),
        selectedIds: [],
        lastCheckedIndex: null,
        allItemIds: @js($items->pluck('id')->values()),
        bulkCustomerId: '',
        bulkCustomerSearch: '',
        bulkCustomerOpen: false,
        toggleAll() {
            if (this.selectedIds.length === this.allItemIds.length) {
                this.selectedIds = [];
            } else {
                this.selectedIds = [...this.allItemIds];
            }
            this.lastCheckedIndex = null;
        },
        toggleRow(id, index, event) {
            const isChecked = event ? event.target.checked : !this.selectedIds.includes(id);
            if (event && event.shiftKey && this.lastCheckedIndex !== null) {
                const start = Math.min(this.lastCheckedIndex, index);
                const end = Math.max(this.lastCheckedIndex, index);
                const rangeIds = this.allItemIds.slice(start, end + 1);
                if (isChecked) {
                    const set = new Set(this.selectedIds);
                    rangeIds.forEach(rid => set.add(rid));
                    this.selectedIds = Array.from(set);
                } else {
                    const removeSet = new Set(rangeIds);
                    this.selectedIds = this.selectedIds.filter(rid => !removeSet.has(rid));
                }
            } else {
                if (isChecked) {
                    if (!this.selectedIds.includes(id)) this.selectedIds.push(id);
                } else {
                    this.selectedIds = this.selectedIds.filter(x => x !== id);
                }
            }
            this.lastCheckedIndex = index;
        },
        filteredBulkCustomers() {
            const q = (this.bulkCustomerSearch || '').toLowerCase().trim();
            if (!q) return this.customers;
            return this.customers.filter(c =>
                (c.name || '').toLowerCase().includes(q) ||
                (c.phone || '').toLowerCase().includes(q) ||
                (c.role || '').toLowerCase().includes(q)
            );
        },
        selectBulkCustomer(c) {
            this.bulkCustomerId = c.uid;
            this.bulkCustomerSearch = c.label;
            this.bulkCustomerOpen = false;
        },
        clearBulkCustomer() {
            this.bulkCustomerId = '';
            this.bulkCustomerSearch = '';
            this.bulkCustomerOpen = false;
        },
        itemStatus: 'in_stock',
        selectedCustomerId: '',
        customerSearch: '',
        customerOpen: false,
        filteredCustomers() {
            const q = (this.customerSearch || '').toLowerCase().trim();
            if (!q) return this.customers;
            return this.customers.filter(c =>
                (c.name || '').toLowerCase().includes(q) ||
                (c.phone || '').toLowerCase().includes(q) ||
                (c.role || '').toLowerCase().includes(q)
            );
        },
        selectCustomer(c) {
            this.selectedCustomerId = c.uid;
            this.customerSearch = c.label;
            this.customerOpen = false;
            if (this.itemStatus === 'in_stock' || !this.itemStatus) {
                this.itemStatus = 'allocated';
            }
        },
        clearCustomer() {
            this.selectedCustomerId = '';
            this.customerSearch = '';
            this.customerOpen = false;
            if (this.itemStatus === 'allocated') {
                this.itemStatus = 'in_stock';
            }
        },
        onStatusChange() {
            if (this.itemStatus === 'in_stock') {
                this.selectedCustomerId = '';
                this.customerSearch = '';
            }
        },
        openAdd() {
            this.modalMode = 'add';
            this.editAction = '';
            this.formValues = Object.assign({}, this.defaults);
            this.itemStatus = 'in_stock';
            this.selectedCustomerId = '';
            this.customerSearch = '';
            this.customerOpen = false;
            this.modalOpen = true;
        },
        openEdit(itemId, actionUrl) {
            this.modalMode = 'edit';
            this.editAction = actionUrl;
            const row = this.itemsData[itemId] || {};
            this.formValues = Object.assign({}, this.defaults, row);
            this.itemStatus = row._status || 'in_stock';
            this.selectedCustomerId = row._customer_id || '';
            this.customerSearch = row._customer_label || '';
            this.customerOpen = false;
            this.modalOpen = true;
        }
     }">

    @if(session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-[13px] font-medium text-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-[13px] text-rose-700">
            <ul class="list-disc pl-4 space-y-0.5">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($types->isEmpty())
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-12 text-center">
            <div class="mx-auto w-12 h-12 rounded-2xl bg-slate-100 text-slate-500 flex items-center justify-center mb-3">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                </svg>
            </div>
            <h2 class="text-base font-bold text-slate-800">Inventory is Empty</h2>
            <p class="text-xs text-slate-500 mt-1 max-w-md mx-auto">
                No inventory product tabs have been created yet. Create product categories (such as GPS, SIM, Camera) and their fields from Settings.
            </p>
            @if($isAdmin)
                <a href="{{ route('settings.index', ['tab' => 'inventory']) }}"
                   class="mt-4 inline-flex items-center gap-1.5 rounded-xl bg-brand text-white px-4 py-2 text-[13px] font-semibold hover:opacity-95 transition">
                    <span>Configure Inventory in Settings →</span>
                </a>
            @endif
        </div>
    @else
        {{-- Category Tabs + Settings Link --}}
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5 bg-white p-1.5 rounded-xl border border-line">
                @foreach($types as $type)
                    @php $isActive = $activeType && $activeType->id === $type->id; @endphp
                    <a href="{{ route('inventory.index', ['type' => $type->id]) }}"
                       class="px-3.5 py-1.5 rounded-lg text-[13px] font-semibold transition {{ $isActive ? 'bg-brand text-white shadow-sm' : 'text-slate-600 hover:bg-mist hover:text-ink' }}">
                        {{ $type->name }}
                    </a>
                @endforeach
            </div>

            @if($isAdmin && $activeType)
                <a href="{{ route('settings.index', ['tab' => 'inventory', 'inv_type' => $activeType->id]) }}"
                   class="inline-flex items-center gap-1.5 rounded-xl border border-line bg-white px-3 py-1.5 text-[12px] font-semibold text-slate-600 hover:text-brand hover:border-brand/40 transition">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    <span>Edit {{ $activeType->name }} Fields</span>
                </a>
            @endif
        </div>

        {{-- Toolbar: Search & Add Item --}}
        <div class="flex flex-wrap items-center justify-between gap-3 bg-white p-3.5 rounded-xl border border-line">
            <form method="GET" action="{{ route('inventory.index') }}" class="flex items-center gap-2 flex-1 min-w-[240px] max-w-md">
                <input type="hidden" name="type" value="{{ $activeType->id }}">
                <input name="q" value="{{ $search }}" placeholder="Search {{ $activeType->name }}..."
                       class="flex-1 rounded-lg border border-line px-3 py-1.5 text-[13px] focus:outline-none focus:border-brand">
                <button type="submit" class="rounded-lg bg-slate-800 text-white px-3.5 py-1.5 text-[12px] font-semibold hover:bg-slate-700 transition">
                    Search
                </button>
                @if($search !== '')
                    <a href="{{ route('inventory.index', ['type' => $activeType->id]) }}"
                       class="rounded-lg border border-line px-2.5 py-1.5 text-[12px] text-slate-600 hover:bg-mist">
                        Clear
                    </a>
                @endif
            </form>

            <div class="flex items-center gap-2">
                <span class="text-xs text-slate-500 font-medium">{{ $items->count() }} {{ Str::plural('item', $items->count()) }}</span>
                <a href="{{ route('inventory-allocations.index') }}"
                   class="inline-flex items-center gap-1.5 rounded-xl border border-amber-300 bg-amber-50 text-amber-800 px-3.5 py-2 text-[12px] font-semibold hover:bg-amber-100 transition">
                    <span>Allocate to Customer →</span>
                </a>
                @if($formFields->isNotEmpty())
                    <button type="button" @click="openAdd()"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-brand text-white px-4 py-2 text-[13px] font-semibold hover:opacity-95 transition">
                        <span>+ Add {{ $activeType->name }}</span>
                    </button>
                @endif
            </div>
        </div>

        {{-- Dynamic Table --}}
        <div class="rounded-2xl border border-line bg-white overflow-hidden">
            @if($formFields->isEmpty() && $tableFields->isEmpty())
                <div class="p-10 text-center">
                    <div class="text-sm font-bold text-slate-700">No Fields Configured for {{ $activeType->name }}</div>
                    <p class="text-xs text-slate-500 mt-1">
                        Add custom fields for <strong>{{ $activeType->name }}</strong> in Settings to enable the table and Add/Edit form.
                    </p>
                    @if($isAdmin)
                        <a href="{{ route('settings.index', ['tab' => 'inventory', 'inv_type' => $activeType->id]) }}"
                           class="mt-3 inline-flex items-center gap-1 rounded-lg bg-brand-soft text-brand px-3.5 py-1.5 text-xs font-bold hover:bg-brand hover:text-white transition">
                            Configure {{ $activeType->name }} Fields →
                        </a>
                    @endif
                </div>
            @elseif($tableFields->isEmpty())
                <div class="p-8 text-center text-xs text-slate-500">
                    No fields are marked "Show in Table" for <strong>{{ $activeType->name }}</strong>. Enable "Table" on fields in Settings.
                </div>
            @elseif($items->isEmpty())
                <div class="p-10 text-center text-xs text-slate-500">
                    No {{ $activeType->name }} inventory items found{{ $search !== '' ? ' for "' . e($search) . '"' : '' }}.
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-[13px] border-collapse">
                        <thead>
                            <tr class="bg-mist text-slate-500 uppercase tracking-wide text-[11px]">
                                <th class="text-center font-bold px-3 py-2.5 border-b border-r border-line w-10">
                                    <input type="checkbox"
                                           @click="toggleAll()"
                                           :checked="allItemIds.length > 0 && selectedIds.length === allItemIds.length"
                                           class="rounded border-slate-300 text-brand focus:ring-brand cursor-pointer">
                                </th>
                                <th class="text-left font-bold px-3 py-2.5 border-b border-r border-line w-12">#</th>
                                @foreach($tableFields as $col)
                                    <th class="text-left font-bold px-3 py-2.5 border-b border-r border-line">{{ $col->label }}</th>
                                @endforeach
                                <th class="text-left font-bold px-3 py-2.5 border-b border-r border-line">Status</th>
                                <th class="text-left font-bold px-3 py-2.5 border-b border-r border-line">Allocated To</th>
                                <th class="text-center font-bold px-3 py-2.5 border-b border-line w-28">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach($items as $idx => $item)
                                @php
                                    $isAllocated = strtolower((string) $item->status) === 'allocated';
                                    $allocName = $item->allocated_customer_name ?: $item->allocatedCustomer?->name;
                                    $allocPhone = $item->allocated_customer_phone ?: $item->allocatedCustomer?->phone;
                                @endphp
                                <tr class="hover:bg-mist/40 transition" :class="selectedIds.includes({{ $item->id }}) ? 'bg-sky-50/40' : ''">
                                    <td class="px-3 py-2.5 border-r border-line text-center">
                                        <input type="checkbox"
                                               :checked="selectedIds.includes({{ $item->id }})"
                                               @click="toggleRow({{ $item->id }}, {{ $idx }}, $event)"
                                               class="rounded border-slate-300 text-brand focus:ring-brand cursor-pointer">
                                    </td>
                                    <td class="px-3 py-2.5 border-r border-line text-slate-400 text-xs">{{ $idx + 1 }}</td>
                                    @foreach($tableFields as $col)
                                        @php $val = $item->fieldValue($col->key); @endphp
                                        <td class="px-3 py-2.5 border-r border-line text-slate-700">
                                            {{ ($val !== null && $val !== '') ? $val : '—' }}
                                        </td>
                                    @endforeach
                                    <td class="px-3 py-2.5 border-r border-line">
                                        @if($isAllocated)
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800 border border-amber-200">
                                                Allocated
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                {{ $item->statusLabel() }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2.5 border-r border-line text-xs">
                                        @if($isAllocated && ($allocName || $allocPhone))
                                            <div class="font-semibold text-slate-800">{{ $allocName ?: '—' }}</div>
                                            @if($allocPhone)
                                                <div class="text-[11px] text-slate-500">{{ $allocPhone }}</div>
                                            @endif
                                        @else
                                            <span class="text-slate-400">—</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 text-center">
                                        <div class="inline-flex items-center gap-1.5">
                                            @if($formFields->isNotEmpty())
                                                <button type="button"
                                                        @click="openEdit({{ $item->id }}, '{{ route('inventory.update', $item) }}')"
                                                        class="px-2.5 py-1 rounded-lg border border-line text-[11px] font-semibold text-slate-700 hover:bg-mist transition">
                                                    Edit
                                                </button>
                                            @endif
                                            <form method="POST" action="{{ route('inventory.destroy', $item) }}"
                                                  onsubmit="return confirm('Delete this {{ $activeType->name }} item?')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit"
                                                        class="px-2.5 py-1 rounded-lg border border-rose-200 text-[11px] font-semibold text-rose-600 hover:bg-rose-50 transition">
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- Add / Edit Modal --}}
        @if($formFields->isNotEmpty())
            <div x-show="modalOpen" x-cloak
                 class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4"
                 @keydown.escape.window="modalOpen = false">
                <div class="w-full max-w-lg rounded-2xl bg-white border border-line shadow-xl overflow-hidden" @click.away="modalOpen = false">
                    <div class="px-5 py-3.5 border-b border-line flex items-center justify-between bg-mist/50">
                        <h3 class="text-sm font-bold text-ink" x-text="modalMode === 'add' ? 'Add {{ $activeType->name }} Item' : 'Edit {{ $activeType->name }} Item'"></h3>
                        <button type="button" @click="modalOpen = false" class="text-slate-400 hover:text-slate-700 text-lg leading-none">&times;</button>
                    </div>

                    <form method="POST" :action="modalMode === 'add' ? '{{ route('inventory.store') }}' : editAction" class="p-5 space-y-3.5">
                        @csrf
                        <template x-if="modalMode === 'edit'">
                            <input type="hidden" name="_method" value="PUT">
                        </template>
                        <input type="hidden" name="inventory_type_id" value="{{ $activeType->id }}">

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            @foreach($formFields as $field)
                                <div class="{{ $field->type === 'textarea' ? 'sm:col-span-2' : '' }}">
                                    <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-600 mb-1">
                                        {{ $field->label }} @if($field->required)<span class="text-rose-500">*</span>@endif
                                    </label>

                                    @if($field->type === 'select')
                                        <select name="fields[{{ $field->key }}]"
                                                x-model="formValues['{{ $field->key }}']"
                                                @required($field->required)
                                                class="w-full rounded-lg border border-line bg-white px-3 py-2 text-[13px]">
                                            <option value="">Select {{ $field->label }}</option>
                                            @foreach($field->options ?? [] as $opt)
                                                <option value="{{ $opt }}">{{ $opt }}</option>
                                            @endforeach
                                        </select>
                                    @elseif($field->type === 'textarea')
                                        <textarea name="fields[{{ $field->key }}]"
                                                  rows="2"
                                                  x-model="formValues['{{ $field->key }}']"
                                                  @required($field->required)
                                                  class="w-full rounded-lg border border-line bg-white px-3 py-2 text-[13px]"></textarea>
                                    @else
                                        @php
                                            $inputType = match($field->type) {
                                                'number' => 'number',
                                                'phone' => 'tel',
                                                'email' => 'email',
                                                'date' => 'date',
                                                'time' => 'time',
                                                default => 'text',
                                            };
                                        @endphp
                                        <input type="{{ $inputType }}"
                                               name="fields[{{ $field->key }}]"
                                               x-model="formValues['{{ $field->key }}']"
                                               @required($field->required)
                                               class="w-full rounded-lg border border-line bg-white px-3 py-2 text-[13px]">
                                    @endif
                                </div>
                            @endforeach

                            {{-- Status --}}
                            <div>
                                <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-600 mb-1">
                                    Status
                                </label>
                                <select name="status" x-model="itemStatus" @change="onStatusChange()"
                                        class="w-full rounded-lg border border-line bg-white px-3 py-2 text-[13px]">
                                    @foreach(\App\Models\InventoryItem::STATUSES as $stKey => $stLabel)
                                        <option value="{{ $stKey }}">{{ $stLabel }}</option>
                                    @endforeach
                                </select>
                            </div>

                            {{-- User Allocation --}}
                            <div>
                                <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-600 mb-1">
                                    Allocate to User
                                </label>
                                <input type="hidden" name="allocated_customer_id" :value="selectedCustomerId">
                                <div class="relative" @click.away="customerOpen = false">
                                    <div class="relative">
                                        <input type="text"
                                               x-model="customerSearch"
                                               @focus="customerOpen = true"
                                               @input="customerOpen = true; selectedCustomerId = ''"
                                               placeholder="Search user or role..."
                                               autocomplete="off"
                                               class="w-full rounded-lg border border-line bg-white pl-3 pr-12 py-2 text-[13px] focus:outline-none focus:border-brand">
                                        <button type="button"
                                                x-show="customerSearch !== ''"
                                                @click="clearCustomer()"
                                                class="absolute right-2 top-1/2 -translate-y-1/2 text-[11px] font-semibold text-slate-400 hover:text-slate-700">
                                            Clear
                                        </button>
                                    </div>
                                    <div x-show="customerOpen" x-cloak
                                         class="absolute z-50 mt-1 w-full max-h-48 overflow-y-auto rounded-xl border border-line bg-white shadow-lg divide-y divide-line">
                                        <template x-if="filteredCustomers().length === 0">
                                            <div class="px-3 py-2 text-xs text-slate-500">No users match.</div>
                                        </template>
                                        <template x-for="c in filteredCustomers()" :key="c.uid">
                                            <button type="button"
                                                    @click="selectCustomer(c)"
                                                    class="w-full text-left px-3 py-2 hover:bg-mist/60 flex items-center justify-between gap-2 transition">
                                                <span class="text-[12px] font-semibold text-slate-800 truncate" x-text="c.name"></span>
                                                <span class="inline-flex items-center gap-1.5 shrink-0">
                                                    <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded"
                                                          :class="c.kind === 'user' ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-100 text-slate-600'"
                                                          x-text="c.role"></span>
                                                    <span x-show="c.phone" class="text-[11px] text-slate-500 font-mono" x-text="c.phone"></span>
                                                </span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="pt-3 border-t border-line flex items-center justify-end gap-2">
                            <button type="button" @click="modalOpen = false"
                                    class="rounded-lg border border-line px-4 py-2 text-[13px] font-semibold text-slate-600 hover:bg-mist">
                                Cancel
                            </button>
                            <button type="submit"
                                    class="rounded-lg bg-brand text-white px-4 py-2 text-[13px] font-semibold hover:opacity-95">
                                <span x-text="modalMode === 'add' ? 'Save Item' : 'Update Item'"></span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        {{-- Floating Bottom-Right Bulk Allocate Bar --}}
        <div x-show="selectedIds.length > 0" x-cloak
             class="fixed bottom-5 right-5 z-40">
            <form method="POST" action="{{ route('inventory.bulk-allocate') }}"
                  class="flex flex-wrap items-center gap-2.5 rounded-full bg-white border border-line shadow-2xl px-4 py-2">
                @csrf
                <input type="hidden" name="inventory_type_id" value="{{ $activeType->id }}">
                <input type="hidden" name="customer_id" :value="bulkCustomerId">
                <template x-for="id in selectedIds" :key="id">
                    <input type="hidden" name="item_ids[]" :value="id">
                </template>

                <span class="w-6 h-6 rounded-full bg-brand text-white text-xs font-bold inline-flex items-center justify-center"
                      x-text="selectedIds.length"></span>
                <span class="text-xs font-bold text-slate-700">Bulk allocate</span>

                <div class="relative w-60" @click.away="bulkCustomerOpen = false">
                    <div class="relative">
                        <input type="text"
                               x-model="bulkCustomerSearch"
                               @focus="bulkCustomerOpen = true"
                               @input="bulkCustomerOpen = true; bulkCustomerId = ''"
                               placeholder="Choose user..."
                               autocomplete="off"
                               class="w-full rounded-full border border-line bg-mist/40 pl-3 pr-10 py-1.5 text-xs font-medium focus:outline-none focus:border-brand">
                        <button type="button"
                                x-show="bulkCustomerSearch !== ''"
                                @click="clearBulkCustomer()"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-[11px] font-bold text-slate-400 hover:text-slate-700">
                            ✕
                        </button>
                    </div>

                    <div x-show="bulkCustomerOpen" x-cloak
                         class="absolute bottom-full mb-2 left-0 w-72 max-h-56 overflow-y-auto rounded-xl border border-line bg-white shadow-xl divide-y divide-line">
                        <template x-if="filteredBulkCustomers().length === 0">
                            <div class="px-3 py-2 text-xs text-slate-500">No users match.</div>
                        </template>
                        <template x-for="c in filteredBulkCustomers()" :key="c.uid">
                            <button type="button"
                                    @click="selectBulkCustomer(c)"
                                    class="w-full text-left px-3 py-2 hover:bg-mist/60 flex items-center justify-between gap-2 transition">
                                <span class="text-xs font-semibold text-slate-800 truncate" x-text="c.name"></span>
                                <span class="inline-flex items-center gap-1.5 shrink-0">
                                    <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded"
                                          :class="c.kind === 'user' ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-100 text-slate-600'"
                                          x-text="c.role"></span>
                                    <span x-show="c.phone" class="text-[11px] text-slate-500 font-mono" x-text="c.phone"></span>
                                </span>
                            </button>
                        </template>
                    </div>
                </div>

                <button type="submit"
                        :disabled="!bulkCustomerId"
                        class="rounded-full bg-brand text-white px-4 py-1.5 text-xs font-bold hover:opacity-95 disabled:opacity-40 disabled:cursor-not-allowed transition">
                    Allocate selected
                </button>
            </form>
        </div>
    @endif
</div>
@endsection
