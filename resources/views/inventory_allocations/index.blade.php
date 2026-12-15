@extends('layouts.app')

@section('title', 'Inventory Allocation')
@section('page-title', 'Inventory Allocation')

@section('content')
<div class="space-y-5"
     x-data="{
        customers: @js($customers),
        categories: @js($categories),
        selectedCustomerId: @js(old('customer_id', '')),
        customerSearch: '',
        customerOpen: false,
        selectedItems: @js(old('items', (object) [])),
        catSearch: {},
        catOpen: {},
        init() {
            if (this.selectedCustomerId) {
                const c = this.customers.find(x => String(x.id) === String(this.selectedCustomerId));
                if (c) this.customerSearch = c.label;
            }
            this.categories.forEach(cat => {
                const chosen = this.selectedItems[cat.id] || '';
                if (chosen) {
                    const it = cat.items.find(i => String(i.id) === String(chosen));
                    if (it) this.catSearch[cat.id] = it.label;
                } else {
                    this.catSearch[cat.id] = '';
                }
                this.catOpen[cat.id] = false;
            });
        },
        filteredCustomers() {
            const q = (this.customerSearch || '').toLowerCase().trim();
            if (!q) return this.customers;
            return this.customers.filter(c =>
                (c.name || '').toLowerCase().includes(q) ||
                (c.phone || '').toLowerCase().includes(q)
            );
        },
        selectCustomer(c) {
            this.selectedCustomerId = c.id;
            this.customerSearch = c.label;
            this.customerOpen = false;
        },
        clearCustomer() {
            this.selectedCustomerId = '';
            this.customerSearch = '';
            this.customerOpen = true;
        },
        selectedCustomerObj() {
            return this.customers.find(c => String(c.id) === String(this.selectedCustomerId)) || null;
        },
        filteredCategoryItems(cat) {
            const q = (this.catSearch[cat.id] || '').toLowerCase().trim();
            if (!q) return cat.items;
            return cat.items.filter(it => (it.label || '').toLowerCase().includes(q));
        },
        selectCategoryItem(catId, item) {
            this.selectedItems[catId] = item.id;
            this.catSearch[catId] = item.label;
            this.catOpen[catId] = false;
        },
        clearCategoryItem(catId) {
            this.selectedItems[catId] = '';
            this.catSearch[catId] = '';
            this.catOpen[catId] = false;
        },
        selectedCount() {
            return Object.values(this.selectedItems).filter(v => v !== '' && v !== null && v !== undefined).length;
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

    <form method="POST" action="{{ route('inventory-allocations.store') }}">
        @csrf

        {{-- Unified Allocation Section: Customer + Dynamic Inventory Dropdowns --}}
        <div class="rounded-2xl border border-line bg-white p-5 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-line">
                <div>
                    <h2 class="text-sm font-bold text-ink">Allocate Inventory to Customer</h2>
                    <p class="text-xs text-slate-500">Select a Call CRM customer and choose available items from each inventory category.</p>
                </div>
                <div class="flex items-center gap-3">
                    <span class="text-[11px] font-semibold px-2.5 py-1 rounded-full bg-sky-50 text-sky-700 border border-sky-200">
                        {{ $customers->count() }} Call CRM {{ Str::plural('Customer', $customers->count()) }}
                    </span>
                    <a href="{{ route('inventory.index') }}"
                       class="text-xs font-bold text-brand hover:underline">
                        View Inventory Tables →
                    </a>
                </div>
            </div>

            @if($categories->isEmpty())
                <div class="rounded-xl border border-dashed border-slate-300 p-8 text-center text-xs text-slate-500">
                    No inventory categories exist yet. Create categories in Settings → Inventory to allocate items here.
                </div>
            @else
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3 items-start">
                    {{-- Customer Searchable Dropdown --}}
                    <div class="rounded-xl border border-sky-200 bg-sky-50/40 p-3 space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <label class="text-[11px] font-bold uppercase tracking-wide text-slate-700">
                                Customer (Call CRM) <span class="text-rose-500">*</span>
                            </label>
                            <span class="text-[10px] font-semibold text-sky-700" x-text="customers.length + ' total'"></span>
                        </div>
                        <input type="hidden" name="customer_id" :value="selectedCustomerId">

                        <div class="relative" @click.away="customerOpen = false">
                            <div class="relative">
                                <input type="text"
                                       x-model="customerSearch"
                                       @focus="customerOpen = true"
                                       @input="customerOpen = true; selectedCustomerId = ''"
                                       placeholder="Search name or phone..."
                                       autocomplete="off"
                                       class="w-full rounded-lg border border-line bg-white pl-3 pr-12 py-2 text-[13px] font-medium focus:outline-none focus:border-brand">
                                <button type="button"
                                        x-show="customerSearch !== ''"
                                        @click="clearCustomer()"
                                        class="absolute right-2 top-1/2 -translate-y-1/2 text-[11px] font-semibold text-slate-400 hover:text-slate-700">
                                    Clear
                                </button>
                            </div>

                            <div x-show="customerOpen" x-cloak
                                 class="absolute z-30 mt-1 w-full max-h-60 overflow-y-auto rounded-xl border border-line bg-white shadow-lg divide-y divide-line">
                                <template x-if="filteredCustomers().length === 0">
                                    <div class="px-3 py-2.5 text-xs text-slate-500">No Call CRM customers match.</div>
                                </template>
                                <template x-for="c in filteredCustomers()" :key="c.id">
                                    <button type="button"
                                            @click="selectCustomer(c)"
                                            class="w-full text-left px-3 py-2 hover:bg-mist/60 flex items-center justify-between gap-2 transition">
                                        <span class="text-[12px] font-semibold text-slate-800 truncate" x-text="c.name"></span>
                                        <span class="text-[11px] text-slate-500 font-mono shrink-0" x-text="c.phone || 'No phone'"></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- Dynamic Inventory Category Dropdowns --}}
                    <template x-for="cat in categories" :key="cat.id">
                        <div class="rounded-xl border border-line bg-mist/30 p-3 space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <label class="text-[11px] font-bold uppercase tracking-wide text-slate-700 truncate" x-text="cat.name"></label>
                                <span class="text-[10px] text-slate-500 shrink-0" x-text="cat.items.length + ' available'"></span>
                            </div>

                            <input type="hidden" :name="'items[' + cat.id + ']'" :value="selectedItems[cat.id] || ''">

                            <div class="relative" @click.away="catOpen[cat.id] = false">
                                <div class="relative">
                                    <input type="text"
                                           x-model="catSearch[cat.id]"
                                           @focus="catOpen[cat.id] = true"
                                           @input="catOpen[cat.id] = true; selectedItems[cat.id] = ''"
                                           :placeholder="'Search ' + cat.name + '...'"
                                           autocomplete="off"
                                           class="w-full rounded-lg border border-line bg-white pl-3 pr-12 py-2 text-[13px] focus:outline-none focus:border-brand">
                                    <button type="button"
                                            x-show="(catSearch[cat.id] || '') !== ''"
                                            @click="clearCategoryItem(cat.id)"
                                            class="absolute right-2 top-1/2 -translate-y-1/2 text-[11px] font-semibold text-slate-400 hover:text-slate-700">
                                        Clear
                                    </button>
                                </div>

                                <div x-show="catOpen[cat.id]" x-cloak
                                     class="absolute z-30 mt-1 w-full max-h-52 overflow-y-auto rounded-xl border border-line bg-white shadow-lg divide-y divide-line">
                                    <template x-if="filteredCategoryItems(cat).length === 0">
                                        <div class="px-3 py-2.5 text-xs text-slate-500">No available items found.</div>
                                    </template>
                                    <template x-for="item in filteredCategoryItems(cat)" :key="item.id">
                                        <button type="button"
                                                @click="selectCategoryItem(cat.id, item)"
                                                class="w-full text-left px-3 py-2 hover:bg-mist/60 flex items-center justify-between gap-2 transition">
                                            <span class="text-[12px] font-medium text-slate-800 truncate" x-text="item.label"></span>
                                            <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 shrink-0" x-text="item.status"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </template>

                    {{-- Notes --}}
                    <div class="rounded-xl border border-line bg-mist/20 p-3 space-y-1.5">
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-700">Notes (Optional)</label>
                        <input type="text" name="notes" value="{{ old('notes') }}" placeholder="Remarks..."
                               class="w-full rounded-lg border border-line bg-white px-3 py-2 text-[13px]">
                    </div>

                    {{-- Submit Button --}}
                    <div class="rounded-xl border border-transparent p-3 flex flex-col justify-end h-full">
                        <button type="submit"
                                :disabled="!selectedCustomerId || selectedCount() === 0"
                                class="w-full rounded-xl bg-brand text-white px-5 py-2.5 text-[13px] font-bold hover:opacity-95 disabled:opacity-40 disabled:cursor-not-allowed transition">
                            Submit Allocation (<span x-text="selectedCount()"></span>)
                        </button>
                    </div>
                </div>
            @endif
        </div>
    </form>

    {{-- Section 3: Allocation History / Active Allocations --}}
    <div class="rounded-2xl border border-line bg-white overflow-hidden">
        <div class="px-5 py-3.5 border-b border-line bg-mist/50 flex items-center justify-between">
            <h2 class="text-sm font-bold text-ink">Allocated Inventory Log</h2>
            <span class="text-xs text-slate-500">Latest {{ $allocations->count() }} allocations</span>
        </div>

        @if($allocations->isEmpty())
            <div class="p-8 text-center text-xs text-slate-500">
                No inventory items have been allocated yet. Select a customer and items above to create an allocation.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-[13px] border-collapse">
                    <thead>
                        <tr class="bg-mist text-slate-500 uppercase tracking-wide text-[11px]">
                            <th class="text-left font-bold px-3.5 py-2.5 border-b border-r border-line">Customer</th>
                            <th class="text-left font-bold px-3.5 py-2.5 border-b border-r border-line">Phone</th>
                            <th class="text-left font-bold px-3.5 py-2.5 border-b border-r border-line">Category</th>
                            <th class="text-left font-bold px-3.5 py-2.5 border-b border-r border-line">Inventory Item</th>
                            <th class="text-left font-bold px-3.5 py-2.5 border-b border-r border-line">Status</th>
                            <th class="text-left font-bold px-3.5 py-2.5 border-b border-r border-line">Allocated At</th>
                            <th class="text-center font-bold px-3.5 py-2.5 border-b border-line">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach($allocations as $alloc)
                            @php
                                $item = $alloc->item;
                                $stillAllocated = $item && strtolower((string) $item->status) === 'allocated' && (int) $item->allocated_customer_id === (int) $alloc->customer_id;
                            @endphp
                            <tr class="hover:bg-mist/30">
                                <td class="px-3.5 py-2.5 border-r border-line font-semibold text-slate-800">{{ $alloc->customer_name }}</td>
                                <td class="px-3.5 py-2.5 border-r border-line text-slate-600 font-mono text-xs">{{ $alloc->customer_phone ?: '—' }}</td>
                                <td class="px-3.5 py-2.5 border-r border-line text-slate-700">{{ $alloc->type?->name ?? '—' }}</td>
                                <td class="px-3.5 py-2.5 border-r border-line text-slate-700">
                                    {{ $item ? $item->displaySummary() : 'Deleted Item' }}
                                </td>
                                <td class="px-3.5 py-2.5 border-r border-line">
                                    @if($stillAllocated)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800 border border-amber-200">
                                            Allocated
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600">
                                            Released
                                        </span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-2.5 border-r border-line text-xs text-slate-500">
                                    {{ $alloc->allocated_at?->format('d M Y, h:i A') ?? '—' }}
                                </td>
                                <td class="px-3.5 py-2 text-center">
                                    @if($stillAllocated)
                                        <form method="POST" action="{{ route('inventory-allocations.release', $item) }}"
                                              onsubmit="return confirm('Release this item back to In Stock?')">
                                            @csrf
                                            <button type="submit"
                                                    class="px-2.5 py-1 rounded-lg border border-line text-[11px] font-semibold text-slate-700 hover:bg-mist transition">
                                                Release
                                            </button>
                                        </form>
                                    @else
                                        <span class="text-xs text-slate-400">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
