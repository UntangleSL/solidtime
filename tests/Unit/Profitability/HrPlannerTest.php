<?php

declare(strict_types=1);

namespace Tests\Unit\Profitability;

use App\Profitability\Hr\HrPersonData;
use App\Profitability\Hr\HrPlan;
use App\Profitability\Hr\HrPlanner;
use App\Profitability\Hr\HrRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCase;

/**
 * Who is who (N-02, O-13) and how HR data becomes working weeks and days off (N-03, N-04, N-06).
 */
#[CoversClass(HrPlanner::class)]
#[CoversClass(HrRules::class)]
#[UsesClass(HrPersonData::class)]
#[UsesClass(HrPlan::class)]
class HrPlannerTest extends TestCase
{
    private const array DOMAINS = ['first.test', 'second.test'];

    private const string TODAY = '2027-03-10';

    /**
     * @param  array<string, mixed>  $values
     */
    private function person(string $id, array $values = []): HrPersonData
    {
        return new HrPersonData(...[
            'id' => $id,
            'name' => 'Person '.$id,
            'email' => $id.'@first.test',
            'contractType' => 'employee',
            'active' => true,
            'entryDate' => null,
            'contractDate' => null,
            'exitDate' => null,
            'calendarId' => null,
            'hours' => [],
            'absences' => [],
            ...$values,
        ]);
    }

    /**
     * @return array{id: string, name: string, email: string, role: string}
     */
    private function member(string $id, string $email, string $role = 'employee'): array
    {
        return ['id' => $id, 'name' => 'Member '.$id, 'email' => $email, 'role' => $role];
    }

    /**
     * @return list<array{from: string, weekly_seconds: int}>
     */
    private function hours(string $from, int $hours): array
    {
        return [['from' => $from, 'weekly_seconds' => $hours * 3600]];
    }

    /**
     * @return array{from: string, weekly_seconds: int, no_minimum: bool, target_percent: int|null}
     */
    private function week(string $from, int $hours, bool $noMinimum = false, ?int $target = null): array
    {
        return ['from' => $from, 'weekly_seconds' => $hours * 3600, 'no_minimum' => $noMinimum, 'target_percent' => $target];
    }

    public function test_an_unknown_active_person_is_new_and_an_inactive_one_is_ignored(): void
    {
        $plan = HrPlanner::plan([$this->person('a'), $this->person('b', ['active' => false])], [], [], [], self::DOMAINS);

        $this->assertSame(['a'], array_map(fn (HrPersonData $person): string => $person->id, $plan->new));
        $this->assertSame([], $plan->skipped);
    }

    public function test_a_member_is_matched_by_address_or_by_the_same_name_in_another_allowed_domain(): void
    {
        $plan = HrPlanner::plan(
            [$this->person('a'), $this->person('b'), $this->person('c')],
            [],
            [$this->member('m1', 'A@first.test', 'owner'), $this->member('m2', 'b@second.test'), $this->member('m3', 'c@elsewhere.test')],
            [],
            self::DOMAINS,
        );

        $this->assertSame(['m1', 'm2'], array_column($plan->matched, 'member_id'));
        // Another company's address with the same name is another person
        $this->assertSame(['c'], array_map(fn (HrPersonData $person): string => $person->id, $plan->new));
    }

    public function test_nobody_removed_or_deactivated_here_comes_back(): void
    {
        $plan = HrPlanner::plan(
            [$this->person('a'), $this->person('b'), $this->person('c'), $this->person('d')],
            ['a' => null, 'b' => 'm2'],
            [$this->member('m2', 'b@first.test', 'placeholder'), $this->member('m3', 'c@first.test', 'placeholder')],
            ['d@first.test'],
            self::DOMAINS,
        );

        $this->assertSame([], $plan->new);
        $this->assertSame([], $plan->matched);
        $this->assertSame([], $plan->linked);
        $this->assertSame(['former', 'former', 'former', 'former'], array_column($plan->skipped, 'reason'));
    }

    public function test_people_that_cannot_be_matched_are_skipped_with_the_reason(): void
    {
        $plan = HrPlanner::plan(
            [$this->person('a', ['email' => null]), $this->person('b', ['email' => 'b@gmail.test']), $this->person('c', ['email' => 'c@third.test'])],
            [],
            [$this->member('m1', 'c@first.test'), $this->member('m2', 'c@second.test')],
            [],
            [...self::DOMAINS, 'third.test'],
        );

        $this->assertSame(['no_address', 'domain', 'ambiguous'], array_column($plan->skipped, 'reason'));
    }

    public function test_the_link_wins_over_the_address_and_a_member_is_linked_once(): void
    {
        $plan = HrPlanner::plan(
            [$this->person('a', ['email' => 'renamed@first.test', 'active' => false]), $this->person('b', ['email' => 'old@first.test'])],
            ['a' => 'm1'],
            [$this->member('m1', 'old@first.test')],
            [],
            self::DOMAINS,
        );

        $this->assertSame(['a' => 'm1'], $plan->linked);
        $this->assertSame(['ambiguous'], array_column($plan->skipped, 'reason'));
    }

    public function test_a_person_added_again_in_the_hr_app_takes_over_the_member(): void
    {
        $plan = HrPlanner::plan([$this->person('b', ['email' => 'x@first.test'])], ['gone' => 'm1'], [$this->member('m1', 'x@first.test')], [], self::DOMAINS);

        $this->assertSame(['m1'], array_column($plan->matched, 'member_id'));
    }

    public function test_hours_keep_our_target_on_the_dates_it_changed(): void
    {
        $person = $this->person('a', ['hours' => [...$this->hours('2027-01-01', 40), ...$this->hours('2027-04-01', 30)]]);
        $current = [['from' => '2026-06-01', 'target_percent' => 70], ['from' => '2027-02-01', 'target_percent' => 80]];

        $this->assertSame([
            $this->week('2027-01-01', 40, false, 70),
            $this->week('2027-02-01', 40, false, 80),
            $this->week('2027-04-01', 30, false, 80),
        ], HrRules::workWeeks($person, null, $current, self::TODAY));
    }

    public function test_the_same_input_gives_the_same_rows_the_second_time(): void
    {
        $person = $this->person('a', [
            'entryDate' => '2026-02-01', 'contractDate' => '2027-01-01', 'exitDate' => '2027-06-30',
            'hours' => $this->hours('2026-02-01', 40),
        ]);
        $first = HrRules::workWeeks($person, null, [['from' => '2027-02-01', 'target_percent' => 80]], self::TODAY);
        $current = array_map(fn (array $row): array => ['from' => $row['from'], 'target_percent' => $row['target_percent']], $first);

        $this->assertSame([
            $this->week('2026-02-01', 40, true),
            $this->week('2027-01-01', 40),
            $this->week('2027-02-01', 40, false, 80),
            $this->week('2027-07-01', 0),
        ], $first);
        $this->assertSame($first, HrRules::workWeeks($person, null, $current, self::TODAY));
    }

    public function test_interns_and_freelancers_have_no_minimum_since_they_joined(): void
    {
        $intern = $this->person('a', ['contractType' => 'intern', 'entryDate' => '2026-09-01', 'hours' => $this->hours('2026-10-01', 30)]);
        $freelance = $this->person('b', ['contractType' => 'freelance']);

        $this->assertSame([$this->week('2026-09-01', 0, true), $this->week('2026-10-01', 30, true)], HrRules::workWeeks($intern, null, [], self::TODAY));
        $this->assertSame([$this->week('2027-01-01', 0, true)], HrRules::workWeeks($freelance, null, [], self::TODAY));
    }

    public function test_a_change_of_contract_applies_from_the_day_it_is_seen_or_from_the_contract(): void
    {
        $leavesPayroll = $this->person('a', ['contractType' => 'freelance', 'entryDate' => '2025-01-01', 'contractDate' => '2025-01-01', 'hours' => $this->hours('2025-01-01', 40)]);
        $hired = $this->person('b', ['entryDate' => '2026-09-01', 'contractDate' => '2027-03-15', 'hours' => $this->hours('2026-09-01', 40)]);

        $this->assertSame([$this->week('2025-01-01', 40), $this->week('2027-03-10', 40, true)], HrRules::workWeeks($leavesPayroll, '2027-03-10', [], self::TODAY));
        $this->assertSame([$this->week('2026-09-01', 40, true), $this->week('2027-03-15', 40)], HrRules::workWeeks($hired, '2027-03-10', [], self::TODAY));
    }

    public function test_an_employee_without_hours_gets_no_rows_and_never_a_week_of_zero(): void
    {
        $this->assertSame([], HrRules::workWeeks($this->person('a', ['entryDate' => '2020-01-01']), null, [], self::TODAY));

        // An internship that ended while the hours are not filled in yet
        $hired = $this->person('b', ['entryDate' => '2026-09-01', 'contractDate' => '2027-01-01']);
        $this->assertSame([$this->week('2026-09-01', 0, true)], HrRules::workWeeks($hired, null, [], self::TODAY));
    }

    public function test_overlapping_absences_become_one_range_of_weekdays(): void
    {
        $this->assertSame([
            ['2027-08-02', '2027-08-20'],
            ['2027-12-24', '2027-12-24'],
        ], HrRules::mergeRanges([
            ['2027-12-24', '2027-12-26'],
            ['2027-08-10', '2027-08-12'],
            ['2027-07-31', '2027-08-15'],
            ['2027-08-13', '2027-08-21'],
            // A weekend alone is no day off
            ['2027-09-04', '2027-09-05'],
        ]));
    }
}
