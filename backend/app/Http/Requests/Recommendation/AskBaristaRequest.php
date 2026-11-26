<?php

namespace App\Http\Requests\Recommendation;

use Illuminate\Foundation\Http\FormRequest;

class AskBaristaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('query')) {
            $raw = $this->input('query');
            if (is_string($raw)) {
                $this->merge([
                    'query' => trim((string) preg_replace('/\s+/u', ' ', $raw)),
                ]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'query' => ['required', 'string', 'min:3', 'max:250'],
            'lat' => ['nullable', 'required_with:lon', 'numeric', 'between:-90,90'],
            'lon' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'query.required' => 'Vui lòng nhập yêu cầu đồ uống của bạn.',
            'query.min' => 'Yêu cầu cần tối thiểu 3 ký tự để AI Barista hiểu đúng ý bạn.',
            'query.max' => 'Yêu cầu tối đa 250 ký tự.',
        ];
    }
}
