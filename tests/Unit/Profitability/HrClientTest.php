<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Microsoft365\MicrosoftConfig;
use App\Profitability\Hr\HrClient;
use App\Profitability\Hr\HrConfig;
use App\Profitability\Hr\HrException;
use App\Profitability\Hr\HrPersonData;
use App\Profitability\Hr\HrSnapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCase;

/**
 * Reading the HR app: complete and exactly as documented, or a failure with a fixed reason (N-08).
 */
#[CoversClass(HrClient::class)]
#[CoversClass(HrConfig::class)]
#[CoversClass(HrException::class)]
#[UsesClass(HrPersonData::class)]
#[UsesClass(HrSnapshot::class)]
#[UsesClass(MicrosoftConfig::class)]
class HrClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Config::set('hr.url', 'https://hr.test/');
        Config::set('hr.token', 'secret-key');
        Config::set('microsoft365.organization_id', '7f0a5bd3-6d0f-4b43-8f4e-3e0b1f0f6a11');
    }

    /**
     * @param  array<string, mixed>  $replace  resource => body or response
     */
    private function fake(array $replace = []): void
    {
        $bodies = [
            'people' => ['people' => [[
                'id' => 'p1', 'name' => 'One', 'email' => 'One@First.test', 'contractType' => 'employee', 'active' => true,
                'entryDate' => '2020-01-01', 'contractDate' => null, 'exitDate' => null, 'calendarId' => 'madrid',
            ]]],
            'hours' => ['hours' => [
                ['personId' => 'p1', 'weeklyHours' => 37.5, 'validFrom' => '2027-02-01'],
                ['personId' => 'p1', 'weeklyHours' => 40, 'validFrom' => '2020-01-01'],
            ]],
            'calendars' => ['calendars' => [['id' => 'madrid', 'name' => 'Madrid', 'holidays' => [
                ['date' => '2027-01-06', 'description' => 'Reyes'],
            ]]]],
            'absences' => ['absences' => [['id' => 'a1', 'personId' => 'p1', 'startDate' => '2027-08-02', 'endDate' => '2099-12-31']]],
            ...$replace,
        ];
        $fakes = [];
        foreach ($bodies as $resource => $body) {
            $fakes['https://hr.test/api/data/'.$resource.'*'] = is_array($body) ? Http::response($body) : $body;
        }
        Http::fake($fakes);
    }

    private function read(): HrSnapshot
    {
        return app(HrClient::class)->snapshot('2027-01-01', '2028-12-31');
    }

    public function test_it_reads_the_four_lists_with_the_key(): void
    {
        $this->fake();

        $snapshot = $this->read();

        $person = $snapshot->people[0];
        $this->assertSame('one@first.test', $person->email);
        $this->assertSame([
            ['from' => '2020-01-01', 'weekly_seconds' => 144000],
            ['from' => '2027-02-01', 'weekly_seconds' => 135000],
        ], $person->hours);
        $this->assertSame([['2027-08-02', '2028-12-31']], $person->absences);
        $this->assertSame([['id' => 'madrid', 'name' => 'Madrid', 'holidays' => ['2027-01-06' => 'Reyes']]], $snapshot->calendars);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secret-key')
            && $request->url() === 'https://hr.test/api/data/absences?from=2027-01-01&to=2028-12-31');
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function failures(): array
    {
        $person = ['id' => 'p1', 'name' => 'One', 'email' => null, 'contractType' => 'employee', 'active' => true];

        return [
            'wrong key' => ['hours', 401, HrException::KEY],
            'server error' => ['absences', 500, HrException::UNAVAILABLE],
            'a redirect is not followed' => ['people', 302, HrException::UNAVAILABLE],
            'wrong parameters' => ['absences', 400, HrException::UNAVAILABLE],
            'no people' => ['people', ['people' => []], HrException::EMPTY],
            'another shape' => ['hours', ['data' => []], HrException::MALFORMED],
            'an unknown contract type' => ['people', ['people' => [[...$person, 'contractType' => 'other']]], HrException::MALFORMED],
            'the same person twice' => ['people', ['people' => [$person, $person]], HrException::MALFORMED],
            'a date that does not exist' => ['people', ['people' => [[...$person, 'exitDate' => '2027-02-30']]], HrException::MALFORMED],
            'hours as text' => ['hours', ['hours' => [['personId' => 'p1', 'weeklyHours' => '40', 'validFrom' => '2027-01-01']]], HrException::MALFORMED],
            'an absence that ends before it starts' => ['absences', ['absences' => [['id' => 'a', 'personId' => 'p1', 'startDate' => '2027-02-02', 'endDate' => '2027-02-01']]], HrException::MALFORMED],
        ];
    }

    #[DataProvider('failures')]
    public function test_anything_unexpected_is_a_failure_and_never_a_shorter_list(string $resource, mixed $answer, string $reason): void
    {
        $this->fake([$resource => is_int($answer) ? Http::response(['error' => 'text'], $answer) : $answer]);

        try {
            $this->read();
            $this->fail('No failure');
        } catch (HrException $exception) {
            $this->assertSame($reason, $exception->reason);
            $this->assertSame($reason, $exception->getMessage());
        }
    }

    public function test_the_connection_is_off_without_a_key_or_over_plain_http(): void
    {
        $config = app(HrConfig::class);
        $this->assertTrue($config->isConfigured());
        $this->assertSame('hr.test', $config->host());

        Config::set('hr.url', 'http://hr.test');
        $this->assertFalse($config->isConfigured());

        Config::set('hr.url', 'https://hr.test');
        Config::set('hr.token', ' ');
        $this->assertFalse($config->isConfigured());
        $this->expectException(HrException::class);
        $this->read();
    }
}
