<?php

namespace Tests\Unit;

use App\Services\Payroll\AmountInWordsService;
use App\Support\CsvSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CsvSanitizerAndAmountInWordsTest extends TestCase
{
    #[DataProvider('csvCellCases')]
    public function test_csv_sanitizer_neutralizes_formula_injection(mixed $input, string $expected): void
    {
        $this->assertSame($expected, CsvSanitizer::cell($input));
    }

    public static function csvCellCases(): array
    {
        return [
            'equals' => ['=CMD("calc")', "'=CMD(\"calc\")"],
            'plus' => ['+SUM(A1:A2)', "'+SUM(A1:A2)"],
            'minus' => ['-1+1', "'-1+1"],
            'at' => ['@SUM(1,1)', "'@SUM(1,1)"],
            'tab prefix' => ["\t=1+1", "'\t=1+1"],
            'cr prefix' => ["\r=1+1", "'\r=1+1"],
            'space before formula' => ['  =HYPERLINK("http://evil")', "'  =HYPERLINK(\"http://evil\")"],
            'normal text' => ['Regular Timesheet Entry', 'Regular Timesheet Entry'],
            'numeric' => [42.5, '42.5'],
            'null' => [null, ''],
        ];
    }

    public function test_csv_sanitizer_row_maps_all_cells(): void
    {
        $this->assertSame(
            ['John Doe', "'=1+1", '8.00'],
            CsvSanitizer::row(['John Doe', '=1+1', '8.00'])
        );
    }

    #[DataProvider('amountInWordsCases')]
    public function test_amount_in_words_handles_zero_negative_and_paise(float $amount, string $expected): void
    {
        $service = app(AmountInWordsService::class);

        $this->assertSame($expected, $service->convert($amount));
    }

    public static function amountInWordsCases(): array
    {
        return [
            'zero' => [0.0, 'Zero Only'],
            'whole rupees' => [23750.0, 'Twenty Three Thousand Seven Hundred Fifty Only'],
            'with paise' => [125.50, 'One Hundred Twenty Five and Fifty Paise Only'],
            'negative whole' => [-500.0, 'Minus Five Hundred Only'],
            'negative with paise' => [-100.25, 'Minus One Hundred and Twenty Five Paise Only'],
            'lakhs and paise' => [266250.75, 'Two Lakh Sixty Six Thousand Two Hundred Fifty and Seventy Five Paise Only'],
        ];
    }
}
