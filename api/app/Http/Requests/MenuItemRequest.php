<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MenuItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Scoped to the current restaurant: a category id from another
            // tenant must not be accepted.
            'menu_category_id' => ['required', 'integer', Rule::exists('menu_categories', 'id')->where('tenant_id', app('tenant')->id)],
            'is_available' => ['boolean'],
            'is_featured' => ['boolean'],
            'weight' => ['nullable', 'string', 'max:50'],
            'sort_order' => ['integer'],
            'seo_title' => ['nullable', 'array'],
            'seo_title.*' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'array'],
            'seo_description.*' => ['nullable', 'string', 'max:500'],
            'seo_og_image' => ['nullable', 'string', 'max:2048'],
            'translations' => ['array'],
            'prices' => ['array'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'translations.*.locale' => ['required', 'string'],
            'translations.*.name' => ['required', 'string'],
            'translations.*.description' => ['nullable', 'string'],
            'prices.*.currency' => ['required', 'string', 'size:3'],
            // A negative price would subtract from every bill it lands on.
            'prices.*.price' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ];
    }
}
