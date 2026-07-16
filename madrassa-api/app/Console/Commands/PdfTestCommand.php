<?php

namespace App\Console\Commands;

use App\Services\PdfImport\BmceStatementParser;
use Illuminate\Console\Command;

class PdfTestCommand extends Command
{
    protected $signature = 'pdf:test {path} {--raw : dump raw extracted text instead of parsing}';
    protected $description = 'Spike: parse a BMCE statement PDF and print the structured result + verification.';

    public function handle(): int
    {
        $path = $this->argument('path');

        if (!is_file($path)) {
            $this->error("File not found: {$path}");
            return self::FAILURE;
        }

        if ($this->option('raw')) {
            $text = (new \Smalot\PdfParser\Parser())->parseFile($path)->getText();
            $this->line($text);
            return self::SUCCESS;
        }

        $result = (new BmceStatementParser())->parse($path);
        $verification = $result->verify();

        $this->info('=== SUMMARY ===');
        $this->line("Period:          {$result->periodStart} → {$result->periodEnd}");
        $this->line("Opening balance: {$result->openingBalance}");
        $this->line("Closing balance: {$result->closingBalance}");
        $this->line('Transactions:    ' . count($result->transactions));
        $this->newLine();

        $this->info('=== VERIFICATION ===');
        $line = fn (string $label, string $printed, string $computed, bool $ok) =>
            $this->line(sprintf('%-8s printed=%-14s computed=%-14s %s',
                $label, $printed, $computed, $ok ? 'OK' : 'MISMATCH'));

        $line('Debit', $verification['printed_debit'], $verification['computed_debit'], $verification['debit_ok']);
        $line('Credit', $verification['printed_credit'], $verification['computed_credit'], $verification['credit_ok']);
        $this->newLine();

        $this->info('=== FIRST 5 TRANSACTIONS ===');
        foreach (array_slice($result->transactions, 0, 5) as $i => $t) {
            $this->line(sprintf(
                "#%d [%s] %s %s  ref=%s",
                $i + 1,
                $t->direction,
                $t->bookingDate,
                str_pad($t->amount, 10, ' ', STR_PAD_LEFT),
                $t->referenceCode ?? '-',
            ));
            $this->line('    ' . mb_strimwidth($t->description, 0, 100, '...'));
        }
        $this->newLine();

        $this->info('=== FULL JSON WRITTEN TO /tmp/bmce-parsed.json ===');
        file_put_contents('/tmp/bmce-parsed.json', json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $verification['debit_ok'] && $verification['credit_ok'] ? self::SUCCESS : self::FAILURE;
    }
}
