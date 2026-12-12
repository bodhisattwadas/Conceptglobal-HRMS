<?php

namespace App\Services\Payroll;

class AmountInWordsService
{
    private array $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private array $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    public function convert(float|int|string $amount): string
    {
        $normalized = round((float) $amount, 2);

        if ($normalized == 0.0) {
            return 'Zero Only';
        }

        $isNegative = $normalized < 0;
        $totalPaise = (int) round(abs($normalized) * 100);
        $rupees = intdiv($totalPaise, 100);
        $paise = $totalPaise % 100;

        $parts = [];

        if ($rupees > 0) {
            $parts[] = trim($this->convertNumber($rupees));
        }

        if ($paise > 0) {
            $paiseWords = trim($this->convertNumber($paise)).' Paise';
            $parts[] = $rupees > 0 ? 'and '.$paiseWords : $paiseWords;
        }

        $words = implode(' ', $parts).' Only';

        return $isNegative ? 'Minus '.$words : $words;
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
