<?php

namespace App\Http\Requests\Table;

use App\Models\DiningTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDiningTableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge([
                'code' => strtoupper(trim($this->input('code'))),
            ]);
        }

        if (is_string($this->input('name'))) {
            $this->merge([
                'name' => trim($this->input('name')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var DiningTable|null $table */
        $table = $this->route('table');

        return [
            'code' => [
                'required',
                'string',
                'regex:/^[A-Z0-9_-]{2,20}$/',
                Rule::unique('dining_tables', 'code')->ignore($table?->id),
            ],
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:30'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Vui lòng nhập mã bàn.',
            'code.regex' => 'Mã bàn chỉ gồm 2–20 ký tự chữ hoa, số, dấu gạch ngang (-) hoặc gạch dưới (_).',
            'code.unique' => 'Mã bàn này đã tồn tại.',
            'name.required' => 'Vui lòng nhập tên hiển thị của bàn.',
            'name.min' => 'Tên bàn cần ít nhất 2 ký tự.',
            'name.max' => 'Tên bàn tối đa 100 ký tự.',
            'capacity.min' => 'Sức chứa tối thiểu 1 chỗ.',
            'capacity.max' => 'Sức chứa tối đa 30 chỗ.',
        ];
    }
}
