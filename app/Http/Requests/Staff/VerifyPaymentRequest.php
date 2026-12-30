<?php

declare(strict_types=1);

namespace App\Http\Requests\Staff;

use App\Payments\Support\CallbackReference;
use Illuminate\Foundation\Http\FormRequest;

class VerifyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...CallbackReference::rules(),
        ];
    }
}