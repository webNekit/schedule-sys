<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class WorkloadTableReader
{
    /**
     * @return array{
     *     sheet: string,
     *     columns: array<string, int|null>,
     *     headers: list<string>,
     *     rows: list<array{subject: string, group: string, teacher: string, hours_i: int, hours_ii: int, line: int}>
     * }
     */
    public function read(string $path, array $override = []): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);
        $best = null;
        foreach ($book->getWorksheetIterator() as $sheet) {
            $detected = $this->detect($sheet);
            if ($detected !== null && ($best === null || $detected['score'] > $best['score'])) {
                $best = $detected + ['sheet' => $sheet];
            }
        }
        if ($best === null) {
            $sheet = $book->getSheet(0);
            $best = [
                'header' => $this->widestHeaderRow($sheet),
                'score' => 0,
                'columns' => ['subject' => null, 'group' => null, 'teacher' => null, 'hours_i' => null, 'hours_ii' => null, 'hours' => null],
                'sheet' => $sheet,
            ];
        }

        $columns = $best['columns'];
        foreach (['subject', 'group', 'teacher', 'hours_i', 'hours_ii', 'hours'] as $key) {
            if (array_key_exists($key, $override) && $override[$key] !== null && $override[$key] !== '') {
                $columns[$key] = (int) $override[$key];
            }
        }

        $sheet = $best['sheet'];
        $fallbackGroup = $columns['group'] === null ? $this->groupFromSheet($sheet) : '';
        $rows = [];
        if ($columns['subject'] !== null && $columns['teacher'] !== null) {
            $highest = $sheet->getHighestDataRow();
            for ($line = $best['header'] + 1; $line <= $highest; $line++) {
                $subject = $this->cell($sheet, $columns['subject'], $line);
                $group = $columns['group'] !== null ? $this->cell($sheet, $columns['group'], $line) : $fallbackGroup;
                $teacher = $this->cell($sheet, $columns['teacher'], $line);
                if ($subject === '' || mb_strtolower($subject) === 'итого' || mb_strtolower($group) === 'итого') {
                    continue;
                }
                $hoursI = $columns['hours_i'] !== null ? $this->hours($sheet, $columns['hours_i'], $line) : 0;
                $hoursIi = $columns['hours_ii'] !== null ? $this->hours($sheet, $columns['hours_ii'], $line) : 0;
                if ($hoursI === 0 && $hoursIi === 0 && $columns['hours_i'] === null && $columns['hours_ii'] === null && $columns['hours'] !== null) {
                    $hoursI = $this->hours($sheet, $columns['hours'], $line);
                }
                $rows[] = [
                    'subject' => $subject,
                    'group' => $group,
                    'teacher' => $teacher,
                    'hours_i' => $hoursI,
                    'hours_ii' => $hoursIi,
                    'line' => $line,
                ];
            }
        }
        $headers = [];
        $last = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        for ($col = 1; $col <= $last; $col++) {
            $headers[] = $this->cell($sheet, $col, $best['header']) ?: Coordinate::stringFromColumnIndex($col);
        }
        $book->disconnectWorksheets();

        return [
            'sheet' => $sheet->getTitle(),
            'columns' => $columns,
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /** @return array{header: int, score: int, columns: array<string, int|null>}|null */
    private function detect(Worksheet $sheet): ?array
    {
        $best = null;
        $limit = min(20, $sheet->getHighestDataRow());
        $last = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        for ($line = 1; $line <= $limit; $line++) {
            $columns = ['subject' => null, 'group' => null, 'teacher' => null, 'hours_i' => null, 'hours_ii' => null, 'hours' => null];
            for ($col = 1; $col <= $last; $col++) {
                $text = mb_strtolower($this->cell($sheet, $col, $line));
                if ($text === '') {
                    continue;
                }
                if ($columns['subject'] === null && preg_match('/дисциплин|предмет|мдк|практик|наименование/u', $text)) {
                    $columns['subject'] = $col;
                } elseif ($columns['group'] === null && preg_match('/групп|шифр/u', $text)) {
                    $columns['group'] = $col;
                } elseif ($columns['teacher'] === null && preg_match('/фио|преподавател|педагог/u', $text)) {
                    $columns['teacher'] = $col;
                } elseif ($columns['hours_ii'] === null && preg_match('/час/u', $text) && preg_match('/ii|втор|(^|\D)2(\D|$)/u', $text) && ! preg_match('/недел|консультац/u', $text)) {
                    $columns['hours_ii'] = $col;
                } elseif ($columns['hours_i'] === null && preg_match('/час/u', $text) && preg_match('/(^|[^i])i([^i]|$)|перв|(^|\D)1(\D|$)/u', $text) && ! preg_match('/недел|консультац/u', $text)) {
                    $columns['hours_i'] = $col;
                } elseif ($columns['hours'] === null && preg_match('/час/u', $text) && ! preg_match('/недел|консультац/u', $text)) {
                    $columns['hours'] = $col;
                }
            }
            $score = (int) ($columns['subject'] !== null) + (int) ($columns['group'] !== null) + (int) ($columns['teacher'] !== null);
            if ($columns['subject'] !== null && $columns['teacher'] !== null && ($best === null || $score > $best['score'])) {
                $best = ['header' => $line, 'score' => $score, 'columns' => $columns];
            }
        }

        return $best;
    }

    private function widestHeaderRow(Worksheet $sheet): int
    {
        $header = 1;
        $best = 0;
        $limit = min(20, max(1, $sheet->getHighestDataRow()));
        $last = Coordinate::columnIndexFromString($sheet->getHighestDataColumn() ?: 'A');
        for ($line = 1; $line <= $limit; $line++) {
            $count = 0;
            for ($col = 1; $col <= $last; $col++) {
                if ($this->cell($sheet, $col, $line) !== '') {
                    $count++;
                }
            }
            if ($count > $best) {
                $best = $count;
                $header = $line;
            }
        }

        return $header;
    }

    private function groupFromSheet(Worksheet $sheet): string
    {
        $title = trim($sheet->getTitle());
        if (preg_match('/[А-Яа-яA-Za-z]{1,8}-?\d/u', $title)) {
            return $title;
        }
        for ($line = 1; $line <= min(8, $sheet->getHighestDataRow()); $line++) {
            $text = $this->cell($sheet, 1, $line).' '.$this->cell($sheet, 2, $line);
            if (preg_match('/групп[аы]?\s+([^\s,;]+)/iu', $text, $match)) {
                return trim($match[1]);
            }
        }

        return '';
    }

    private function cell(Worksheet $sheet, int $column, int $line): string
    {
        $value = $sheet->getCell([$column, $line])->getCalculatedValue();

        return trim((string) $value);
    }

    private function hours(Worksheet $sheet, int $column, int $line): int
    {
        $value = $sheet->getCell([$column, $line])->getCalculatedValue();

        return is_numeric($value) ? (int) round((float) $value) : 0;
    }
}
