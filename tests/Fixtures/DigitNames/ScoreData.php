<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DigitNames;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;

final class ScoreData extends Data
{
    /**
     * @param  list<int>  $marks
     */
    public function __construct(
        #[MapInputName('3')]
        public readonly string $answer,
        #[MapInputName('4')]
        public readonly array $marks,
    ) {}

    /**
     * @return array<array-key, mixed>
     */
    public static function rules(): array
    {
        return ['4' => 'required|array'];
    }
}
