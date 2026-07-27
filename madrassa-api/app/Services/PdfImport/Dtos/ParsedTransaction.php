<?php

namespace App\Services\PdfImport\Dtos;

final class ParsedTransaction
{
    public function __construct(
        public readonly string $bookingDate,
        public readonly string $valueDate,
        public readonly string $description,
        public readonly string $amount,
        public readonly string $direction,
        public readonly ?string $senderName,
        public readonly string $method,
        public readonly ?string $rib,
        public readonly ?string $referenceCode,
    ) {}

    public function toArray(): array
    {
        return [
            'booking_date' => $this->bookingDate,
            'value_date' => $this->valueDate,
            'description' => $this->description,
            'amount' => $this->amount,
            'direction' => $this->direction,
            'sender_name' => $this->senderName,
            'method' => $this->method,
            'rib' => $this->rib,
            'reference_code' => $this->referenceCode,
        ];
    }
}
