<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DigitNames;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The answers of a form whose questions are numbered. */
final class AnswersRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['9' => $this->header('X-Attempt'), '8' => $this->header('X-Trace')]);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function rules(): array
    {
        return [
            '3' => 'required|string',
            '4' => ['integer', static function (string $attribute, mixed $value, Closure $fail): void {}],
            '5' => ['string', $this->lengthOfAnswer()],
            '6.name' => 'required|string',
            'items.0.x' => 'required|integer',
            '7' => 'array',
            '8' => 'required|string|trace_id',
            '9' => 'required|integer',
        ];
    }

    private function lengthOfAnswer(): mixed
    {
        return config('forms.length');
    }
}
