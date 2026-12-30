<?php

namespace App\Http\Requests;

use App\Domain\Erp\Documents;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSalesDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('sales.manage');
    }

    /**
     * An unchecked urgent checkbox sends nothing, so order forms always submit an explicit flag.
     */
    protected function prepareForValidation(): void
    {
        if ($this->routeIs('sales-orders.*') && Documents::supportsOrderFlags()) {
            $this->merge(['urgent' => $this->boolean('urgent') ? 1 : 0]);
        }
    }

    public function rules(): array
    {
        $quote = $this->routeIs('quotations.*');
        $updating = $this->routeIs('*.update');
        if ($this->routeIs('sales-orders.update') && $this->input('edit_scope') === 'operational') {
            return [
                'edit_scope' => ['required', Rule::in(['operational'])],
                'continue_to_production' => ['sometimes', 'boolean'],
                'version' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'max:2000'],
                'requested_on' => ['nullable', 'date_format:Y-m-d'],
                'target_on' => ['nullable', 'date_format:Y-m-d'],
                'pic_id' => ['nullable', Rule::exists('users', 'id')->where('active', true)],
                'notes' => ['nullable', 'string', 'max:4000'],
                'address' => ['sometimes', 'required', 'string', 'max:2000'],
                'urgent' => ['sometimes', 'boolean'],
                'customer_id' => ['prohibited'],
                'order_date' => ['prohibited'],
                'terms' => ['prohibited'],
                'items' => ['prohibited'],
            ];
        }

        $ownerKey = $quote ? 'quotation_id' : 'sales_order_id';
        $table = $quote ? 'quotations' : 'sales_orders';
        $currentCustomer = $updating ? DB::table($table)->where('id', $this->route('id'))->value('customer_id') : null;
        $existingProducts = $updating ? DB::table($quote ? 'quotation_items' : 'sales_order_items')
            ->where($ownerKey, $this->route('id'))->pluck('product_id')->all() : [];

        return [
            'edit_scope' => ['prohibited'],
            'continue_to_production' => $quote ? ['prohibited'] : ['sometimes', 'boolean'],
            'customer_id' => [$quote ? 'required_without:lead_id' : 'required', 'nullable', Rule::exists('customers', 'id')
                ->where(fn ($query) => $query->where('active', true)->when($currentCustomer !== null, fn ($active) => $active->orWhere('id', $currentCustomer)))],
            'lead_id' => [$quote ? 'nullable' : 'prohibited', 'exists:leads,id'],
            'version' => [$updating ? 'required' : 'prohibited', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'issue_date' => [$quote ? 'required' : 'prohibited', 'date_format:Y-m-d'],
            'order_date' => [$quote ? 'prohibited' : 'required', 'date_format:Y-m-d'],
            'valid_until' => [$quote ? 'required' : 'prohibited', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'requested_on' => ['nullable', 'date_format:Y-m-d'],
            'target_on' => ['nullable', 'date_format:Y-m-d'],
            'pic_id' => ['nullable', Rule::exists('users', 'id')->where('active', true)],
            'terms' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'address' => ['nullable', 'string', 'max:2000'],
            'urgent' => [$quote ? 'prohibited' : 'sometimes', 'boolean'],
            'prospek' => [$quote ? 'prohibited' : 'nullable', 'integer', Rule::exists('leads', 'id')],
        ] + self::itemRules($existingProducts);
    }

    /** @param array<int, int> $existingProducts */
    public static function itemRules(array $existingProducts = []): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:product_id,description,unit,units,unit_price,discount'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')
                ->where(fn ($query) => $query->where('active', true)->orWhereIn('id', $existingProducts))],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.unit' => ['nullable', 'string', 'max:24'],
            'items.*.units' => ['required', 'integer', 'between:1,1000000'],
            'items.*.unit_price' => ['nullable', 'integer', 'between:0,1000000000'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('customer_id') && $this->filled('lead_id')) {
                $validator->errors()->add('lead_id', 'Pilih customer atau prospek.');
            }
        }];
    }
}
