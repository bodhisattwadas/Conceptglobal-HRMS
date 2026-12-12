<?php

namespace App\Support;

class CsvSanitizer
{
    public static function cell(mixed $value): string
    {
        if (is_array($value)) {
            $str = json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
        } else {
            $str = (string) ($value ?? '');
        }

        if (preg_match('/^[\t\r\n ]*[=+\-@]/', $str) === 1) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * @param  array<int|string, mixed>  $cells
     * @return array<int|string, string>
     */
    public static function row(array $cells): array
    {
        return array_map(static fn (mixed $cell): string => self::cell($cell), $cells);
    }
}
