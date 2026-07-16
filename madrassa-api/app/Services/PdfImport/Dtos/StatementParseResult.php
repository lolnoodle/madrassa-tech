<?php

namespace App\Services\PdfImport\Dtos;

final class StatementParseResult
{
    /**
     * @param ParsedTransaction[] $transactions
     */
    public function __construct(
        public readonly string $openingBalance,
        public readonly string $closingBalance,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly array $transactions,
        public readonly string $totalDebit,
        public readonly string $totalCredit,
    ) {}

    public function toArray(): array
    {
        return [
            'opening_balance' => $this->openingBalance,
            'closing_balance' => $this->closingBalance,
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'totals' => [
                'debit' => $this->totalDebit,
                'credit' => $this->totalCredit,
            ],
            'transactions' => array_map(fn ($t) => $t->toArray(), $this->transactions),
        ];
    }

    /**
     * Cross-check: sum of parsed transaction amounts must match the totals
     * printed on the statement. If they don't, the parser has a bug (missed
     * a line, misclassified a direction, or the layout changed).
     */
    public function verify(): array
    {
        $computedDebit = '0.00';
        $computedCredit = '0.00';

        foreach ($this->transactions as $t) {
            if ($t->direction === 'credit') {
                $computedCredit = bcadd($computedCredit, $t->amount, 2);
            } else {
                $computedDebit = bcadd($computedDebit, $t->amount, 2);
            }
        }

        return [
            'debit_ok' => bccomp($computedDebit, $this->totalDebit, 2) === 0,
            'credit_ok' => bccomp($computedCredit, $this->totalCredit, 2) === 0,
            'computed_debit' => $computedDebit,
            'computed_credit' => $computedCredit,
            'printed_debit' => $this->totalDebit,
            'printed_credit' => $this->totalCredit,
        ];
    }
}
