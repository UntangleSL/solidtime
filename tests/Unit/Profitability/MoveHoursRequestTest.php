<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Http\Requests\MoveHoursRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * How many entries one "Move hours" request takes: the dialog lets a person select a whole month and has no
 * limit of its own, so no real month may exceed the server's.
 */
#[CoversClass(MoveHoursRequest::class)]
class MoveHoursRequestTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function numbersOfEntries(): array
    {
        return [
            'one' => [1, true],
            'more than the former limit' => [501, true],
            'one per quarter of an hour in a month of 31 days' => [31 * 24 * 4, true],
            'above the limit' => [MoveHoursRequest::MAX_ENTRIES + 1, false],
        ];
    }

    #[DataProvider('numbersOfEntries')]
    public function test_a_whole_month_fits_in_one_request(int $entries, bool $accepted): void
    {
        // Arrange
        $body = ['project_id' => (string) Str::uuid(), 'entry_ids' => []];
        for ($i = 0; $i < $entries; $i++) {
            $body['entry_ids'][] = (string) Str::uuid();
        }

        // Act
        $validator = Validator::make($body, MoveHoursRequest::create('/', 'POST', $body)->rules());

        // Assert
        $this->assertSame($accepted, $validator->passes());
        $this->assertSame($accepted ? [] : ['entry_ids'], $validator->errors()->keys());
    }
}
