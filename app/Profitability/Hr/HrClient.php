<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads the four lists of the HR app (people, hours, calendars, absences). Read-only.
 *
 * All or nothing: any answer other than 200, and any row that is not what the documentation of the HR app
 * says, is a failure, never a shorter list. Nothing it sees is logged; redirects are not followed, so
 * the key reaches only the configured host.
 */
final class HrClient
{
    public function __construct(private readonly HrConfig $config) {}

    /**
     * @param  string  $from  first Y-m-d of the absences
     * @param  string  $to  last Y-m-d of the absences
     *
     * @throws HrException
     */
    public function snapshot(string $from, string $to): HrSnapshot
    {
        if (! $this->config->isConfigured()) {
            throw new HrException(HrException::KEY);
        }

        $people = $this->rows('people');
        $hours = $this->rows('hours');
        $calendars = $this->rows('calendars');
        $absences = $this->rows('absences', ['from' => $from, 'to' => $to]);
        if ($people === []) {
            throw new HrException(HrException::EMPTY);
        }

        $hoursOf = [];
        foreach ($hours as $row) {
            $weekly = $row['weeklyHours'] ?? null;
            if ((! is_int($weekly) && ! is_float($weekly)) || $weekly < 0 || $weekly > 168) {
                throw new HrException(HrException::MALFORMED);
            }
            // Keyed by date, so a repeated date can't become two rows
            $hoursOf[$this->text($row, 'personId')][$this->date($row, 'validFrom')] = (int) round($weekly * 3600);
        }

        $absencesOf = [];
        foreach ($absences as $row) {
            $start = $this->date($row, 'startDate');
            $end = $this->date($row, 'endDate');
            if ($end < $start) {
                throw new HrException(HrException::MALFORMED);
            }
            // An open-ended leave can carry a far away last day: nothing after the window is needed yet
            $absencesOf[$this->text($row, 'personId')][] = [$start, max($start, min($end, $to))];
        }

        $result = [];
        $seen = [];
        foreach ($people as $row) {
            $id = $this->text($row, 'id');
            $type = $this->text($row, 'contractType');
            if (isset($seen[$id]) || ! in_array($type, HrPersonData::TYPES, true) || ! is_bool($row['active'] ?? null)) {
                throw new HrException(HrException::MALFORMED);
            }
            $seen[$id] = true;

            $personHours = $hoursOf[$id] ?? [];
            ksort($personHours);
            $steps = [];
            foreach ($personHours as $date => $seconds) {
                $steps[] = ['from' => (string) $date, 'weekly_seconds' => $seconds];
            }

            $email = strtolower($this->optionalText($row, 'email') ?? '');
            $result[] = new HrPersonData(
                id: $id,
                name: $this->text($row, 'name'),
                email: $email === '' ? null : $email,
                contractType: $type,
                active: $row['active'],
                entryDate: $this->optionalDate($row, 'entryDate'),
                contractDate: $this->optionalDate($row, 'contractDate'),
                exitDate: $this->optionalDate($row, 'exitDate'),
                calendarId: $this->optionalText($row, 'calendarId'),
                hours: $steps,
                absences: $absencesOf[$id] ?? [],
            );
        }

        return new HrSnapshot($result, $this->calendars($calendars));
    }

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return list<array{id: string, name: string, holidays: array<string, string>}>
     *
     * @throws HrException
     */
    private function calendars(array $rows): array
    {
        $calendars = [];
        foreach ($rows as $row) {
            $holidays = [];
            foreach ($this->listOf($row['holidays'] ?? null) as $holiday) {
                $date = $this->date($holiday, 'date');
                $name = $this->text($holiday, 'description');
                $holidays[$date] = isset($holidays[$date]) ? $holidays[$date].' / '.$name : $name;
            }
            ksort($holidays);
            $calendars[] = [
                'id' => $this->text($row, 'id'),
                'name' => $this->text($row, 'name'),
                'holidays' => $holidays,
            ];
        }

        return $calendars;
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<array-key, mixed>>
     *
     * @throws HrException
     */
    private function rows(string $resource, array $query = []): array
    {
        try {
            $response = Http::acceptJson()
                ->withToken($this->config->token())
                ->withoutRedirecting()
                ->connectTimeout($this->config->seconds('connect_timeout', 5))
                ->timeout($this->config->seconds('timeout', 20))
                ->get($this->config->url().'/api/data/'.$resource, $query);
        } catch (ConnectionException) {
            throw new HrException(HrException::UNAVAILABLE);
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new HrException(HrException::KEY);
        }
        if ($response->status() !== 200) {
            throw new HrException(HrException::UNAVAILABLE);
        }

        $body = $response->json();

        return $this->listOf(is_array($body) ? ($body[$resource] ?? null) : null);
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws HrException
     */
    private function listOf(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new HrException(HrException::MALFORMED);
        }
        $rows = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                throw new HrException(HrException::MALFORMED);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $row
     *
     * @throws HrException
     */
    private function text(array $row, string $key): string
    {
        return $this->optionalText($row, $key) ?? throw new HrException(HrException::MALFORMED);
    }

    /**
     * @param  array<array-key, mixed>  $row
     *
     * @throws HrException
     */
    private function optionalText(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new HrException(HrException::MALFORMED);
        }
        $value = trim($value ?? '');

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<array-key, mixed>  $row
     *
     * @throws HrException
     */
    private function date(array $row, string $key): string
    {
        return $this->optionalDate($row, $key) ?? throw new HrException(HrException::MALFORMED);
    }

    /**
     * @param  array<array-key, mixed>  $row
     *
     * @throws HrException
     */
    private function optionalDate(array $row, string $key): ?string
    {
        $value = $this->optionalText($row, $key);
        if ($value === null) {
            return null;
        }
        // The round trip refuses dates such as 2027-02-30
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new HrException(HrException::MALFORMED);
        }

        return $value;
    }
}
