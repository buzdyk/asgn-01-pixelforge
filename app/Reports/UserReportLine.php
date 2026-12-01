<?php

namespace App\Reports;

/**
 * The sums of the charges of one user in a range. An anonymized user (ADR 0013) keeps its
 * placeholder name and email.
 */
final readonly class UserReportLine
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public bool $anonymized,
        public ReportLine $line,
    ) {}

    /**
     * @return array{id: int, name: string, email: string, anonymized: bool, generations: int, charged: string, providerCost: string, profit: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'anonymized' => $this->anonymized,
            ...$this->line->toArray(),
        ];
    }
}
