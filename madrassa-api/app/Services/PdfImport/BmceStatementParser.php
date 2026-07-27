<?php

namespace App\Services\PdfImport;

use App\Services\PdfImport\Dtos\ParsedTransaction;
use App\Services\PdfImport\Dtos\StatementParseResult;
use RuntimeException;
use Smalot\PdfParser\Parser as SmalotParser;

class BmceStatementParser
{
    // Two amount shapes:
    //   AMOUNT_WITH_SEP: "27 547,82" — has at least one space-separated thousand group
    //   AMOUNT_PLAIN:    "547,82" or "3,00" — no thousands separator
    // We try WITH_SEP first when parsing a line, so amounts like "27 547,82"
    // are not mis-parsed as value-date="27 12" + amount="547,82".
    private const AMOUNT_WITH_SEP = '\d{1,3}(?:\s\d{3})+,\d{2}';
    private const AMOUNT_PLAIN    = '\d+,\d{2}';
    private const AMOUNT_ANY      = '(?:\d{1,3}(?:\s\d{3})+|\d+),\d{2}';

    private const TXN_WITH_SEP  = '/^(\d{2}) (\d{2}) (.+) (\d{2}) (\d{2}) (' . self::AMOUNT_WITH_SEP . ')$/';
    private const TXN_PLAIN     = '/^(\d{2}) (\d{2}) (.+) (\d{2}) (\d{2}) (' . self::AMOUNT_PLAIN . ')$/';
    private const SOLDE_REGEX   = '/^(\d{2}) (\d{2}) SOLDE (' . self::AMOUNT_ANY . ')$/';
    private const PERIOD_REGEX  = '/(\d{2}) (\d{2}) (\d{4}) (\d{2}) (\d{2}) (\d{4})/';
    private const REF_REGEX     = '/SCH-\d{4}-\d{3}/';

    // Payer extraction. The name sits in a different place per method:
    //   wire: "...RECU DE: BOUTAHRA SAAD , MOTIF..."   → after "RECU DE", up to the next comma
    //   cash: "...PAR OUBEL BADR :VERS"                → after "PAR ", up to ":VERS"
    // The colon is optional: bulk transfers read "RECU DE ATIF BENNANE" with no colon.
    // RIB appears on wires as "RIB :<digits>" (the "NUM RIB :" variant shares the "RIB :" suffix).
    private const SENDER_WIRE_REGEX = '/RECU DE:?\s*(.+?)\s*(?:,|$)/';
    private const SENDER_CASH_REGEX = '/PAR (.+?)\s*:VERS/';
    private const RIB_REGEX         = '/RIB :\s*([\d ]+)/';

    private const CREDIT_KEYWORDS = [
        'RECU',
        'CREDIT VIREMENT',
        'VERSEMENT ESPECE',
        'REGLEMENT DE VOTRE REMISE',
    ];

    public function parse(string $path): StatementParseResult
    {
        if (!is_file($path)) {
            throw new RuntimeException("File not found: {$path}");
        }

        $rawText = (new SmalotParser())->parseFile($path)->getText();
        $lines = $this->splitAndTrim($rawText);

        [$periodStart, $periodEnd] = $this->extractPeriod($lines);
        $year = (int) substr($periodStart, 0, 4);

        $openingBalance = $this->extractOpeningBalance($lines);
        [$totalDebit, $totalCredit, $closingBalance] = $this->extractFinalTotals($lines);

        $transactions = $this->extractTransactions($lines, $year);

        return new StatementParseResult(
            openingBalance: $openingBalance,
            closingBalance: $closingBalance,
            periodStart:    $periodStart,
            periodEnd:      $periodEnd,
            transactions:   $transactions,
            totalDebit:     $totalDebit,
            totalCredit:    $totalCredit,
        );
    }

    private function splitAndTrim(string $text): array
    {
        // smalot preserves PDF positional whitespace (long runs of spaces
        // used to align columns). Collapse each line's internal whitespace
        // to single spaces so our regexes can rely on token boundaries.
        $lines = array_map(
            fn ($l) => trim(preg_replace('/\s+/', ' ', $l)),
            explode("\n", $text),
        );
        return array_values(array_filter($lines, fn ($l) => $l !== ''));
    }

    private function extractPeriod(array $lines): array
    {
        foreach ($lines as $line) {
            if (preg_match(self::PERIOD_REGEX, $line, $m)) {
                return [
                    sprintf('%s-%s-%s', $m[3], $m[2], $m[1]),
                    sprintf('%s-%s-%s', $m[6], $m[5], $m[4]),
                ];
            }
        }
        throw new RuntimeException('Could not find statement period');
    }

    private function extractOpeningBalance(array $lines): string
    {
        foreach ($lines as $line) {
            if (preg_match(self::SOLDE_REGEX, $line, $m)) {
                return $this->normalizeAmount($m[3]);
            }
        }
        throw new RuntimeException('Could not find opening SOLDE');
    }

    /**
     * The statement ends with:
     *   <total_debit> <total_credit>   (two amounts on one line, no REPORT prefix)
     *   <closing_balance>              (one amount on the very last line)
     * Scan backward and take the first match of each shape.
     */
    private function extractFinalTotals(array $lines): array
    {
        $singleRe = '/^(' . self::AMOUNT_ANY . ')$/';
        $doubleRe = '/^(' . self::AMOUNT_ANY . ') (' . self::AMOUNT_ANY . ')$/';

        $balance = null;
        $totals = null;

        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = $lines[$i];

            if ($balance === null && preg_match($singleRe, $line, $m)) {
                $balance = $this->normalizeAmount($m[1]);
                continue;
            }

            if ($balance !== null && !str_starts_with($line, 'REPORT ') && preg_match($doubleRe, $line, $m)) {
                $totals = [$this->normalizeAmount($m[1]), $this->normalizeAmount($m[2])];
                break;
            }
        }

        if ($totals === null || $balance === null) {
            throw new RuntimeException('Could not find final totals or closing balance');
        }

        return [$totals[0], $totals[1], $balance];
    }

    private function extractTransactions(array $lines, int $year): array
    {
        $transactions = [];
        $current = null;
        $started = false;

        foreach ($lines as $line) {
            // Skip everything before the opening SOLDE — that's the address block, headers, etc.
            if (!$started) {
                if (preg_match(self::SOLDE_REGEX, $line)) {
                    $started = true;
                }
                continue;
            }

            if ($this->isNoiseLine($line)) {
                continue;
            }

            if (preg_match(self::TXN_WITH_SEP, $line, $m) || preg_match(self::TXN_PLAIN, $line, $m)) {
                if ($current !== null) {
                    $transactions[] = $this->buildTransaction($current, $year);
                }
                $current = [
                    'booking_dd'  => $m[1],
                    'booking_mm'  => $m[2],
                    'description' => trim($m[3]),
                    'value_dd'    => $m[4],
                    'value_mm'    => $m[5],
                    'amount'      => $m[6],
                ];
                continue;
            }

            // Not a new transaction, not noise → continuation of the previous description
            if ($current !== null) {
                $current['description'] .= ' ' . $line;
            }
        }

        if ($current !== null) {
            $transactions[] = $this->buildTransaction($current, $year);
        }

        return $transactions;
    }

    private function buildTransaction(array $c, int $year): ParsedTransaction
    {
        $sender = $this->extractSender($c['description']);

        return new ParsedTransaction(
            bookingDate:   sprintf('%d-%s-%s', $year, $c['booking_mm'], $c['booking_dd']),
            valueDate:     sprintf('%d-%s-%s', $year, $c['value_mm'],   $c['value_dd']),
            description:   $c['description'],
            amount:        $this->normalizeAmount($c['amount']),
            direction:     $this->classifyDirection($c['description']),
            senderName:    $sender['name'],
            method:        $sender['method'],
            rib:           $sender['rib'],
            referenceCode: $this->extractReferenceCode($c['description']),
        );
    }

    private function isNoiseLine(string $line): bool
    {
        if (str_starts_with($line, 'REPORT ')) return true;
        if (preg_match('/^\d+\/\d+/', $line))  return true;
        if (preg_match('/^\d+$/', $line))      return true;
        if ($line === 'AUX')                    return true;
        if (str_contains($line, 'DIRHAM COMPTES COURANTS')) return true;

        // Page-end running totals (two amounts, no date, no REPORT prefix)
        $doubleRe = '/^(' . self::AMOUNT_ANY . ') (' . self::AMOUNT_ANY . ')$/';
        if (preg_match($doubleRe, $line)) return true;

        return false;
    }

    private function classifyDirection(string $description): string
    {
        $upper = strtoupper($description);
        foreach (self::CREDIT_KEYWORDS as $kw) {
            if (str_contains($upper, $kw)) {
                return 'credit';
            }
        }
        return 'debit';
    }

    /**
     * "6 000,00" → "6000.00". Pure string manipulation — no float involved,
     * because money must never touch a float.
     */
    private function normalizeAmount(string $raw): string
    {
        $noSpaces = str_replace(' ', '', $raw);
        [$whole, $cents] = explode(',', $noSpaces);
        return $whole . '.' . $cents;
    }

    private function extractReferenceCode(string $description): ?string
    {
        return preg_match(self::REF_REGEX, $description, $m) ? $m[0] : null;
    }

    /**
     * Pull the payer's identity out of a description blob.
     *
     * The name lives in a different place depending on HOW the money arrived,
     * so we decide the method first — that decision tells us where to look
     * (and whether a single payer even exists). This is why method-detection
     * has to run before name extraction, not after.
     *
     * @return array{name: ?string, method: string, rib: ?string}
     */
    private function extractSender(string $description): array
    {
        $method = $this->detectMethod($description);

        $name = match ($method) {
            'wire' => $this->matchName(self::SENDER_WIRE_REGEX, $description),
            'cash' => $this->matchName(self::SENDER_CASH_REGEX, $description),
            // cheque = a batch of many cheques, no single payer on the line;
            // other = outgoing / unrecognised → nothing to match on → review queue.
            default => null,
        };

        return [
            'name'   => $name,
            'method' => $method,
            'rib'    => $this->extractRib($description),
        ];
    }

    private function detectMethod(string $description): string
    {
        if (str_contains($description, 'VERSEMENT ESPECE'))          return 'cash';
        if (str_contains($description, 'REGLEMENT DE VOTRE REMISE')) return 'cheque';
        if (str_contains($description, 'RECU DE'))                   return 'wire';
        return 'other';
    }

    private function matchName(string $regex, string $description): ?string
    {
        if (!preg_match($regex, $description, $m)) {
            return null;
        }
        // Collapse any leftover internal whitespace, trim the edges.
        $name = trim(preg_replace('/\s+/', ' ', $m[1]));
        return $name === '' ? null : $name;
    }

    private function extractRib(string $description): ?string
    {
        if (!preg_match(self::RIB_REGEX, $description, $m)) {
            return null;
        }
        // RIB digits can arrive space-separated ("011810000 0072..."); solidify them.
        return str_replace(' ', '', trim($m[1]));
    }
}
