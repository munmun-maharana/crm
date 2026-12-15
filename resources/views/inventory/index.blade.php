@extends('layouts.app')

@section('title', 'Inventory')
@section('page-title', 'Inventory')

@section('content')
@php
    $isAdmin = auth()->user()?->isAdmin();
    $itemPayloads = $items->mapWithKeys(function ($item) use ($formFields) {
        $vals = [];
        foreach ($formFields as $f) {
            $vals[$f->key] = $item->fieldValue($f->key) ?? '';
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
        openAdd() {
            this.modalMode = 'add';
            this.editAction = '';
            this.formValues = Object.assign({}, this.defaults);
            this.modalOpen = true;
        },
        openEdit(itemId, actionUrl) {
            this.modalMode = 'edit';
            this.editAction = actionUrl;
            const row = this.itemsData[itemId] || {};
            this.formValues = Object.assign({}, this.defaults, row);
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
                                <tr class="hover:bg-mist/40 transition">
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
    @endif
</div>
@endsection
