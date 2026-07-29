<?php

namespace App\Services\Payroll;

class AmountInWordsService
{
    private array $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    private array $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    public function convert(float|int|string $amount): string
    {
        $number = (int) round((float) $amount);

        if ($number === 0) {
            return 'Zero Only';
        }

        return trim($this->convertNumber($number)).' Only';
    }

    private function convertNumber(int $number): string
    {
        $parts = [];

        foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 100 => 'Hundred'] as $value => $label) {
            if ($number >= $value) {
                $parts[] = $this->convertNumber(intdiv($number, $value)).' '.$label;
                $number %= $value;
            }
        }

        if ($number >= 20) {
            $parts[] = $this->tens[intdiv($number, 10)];
            $number %= 10;
        }

        if ($number > 0) {
            $parts[] = $this->ones[$number];
        }

        return implode(' ', $parts);
    }
}
