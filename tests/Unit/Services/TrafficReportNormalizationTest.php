<?php

namespace Tests\Unit\Services;

use App\Services\ServerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrafficReportNormalizationTest extends TestCase
{
    public function test_valid_report_is_normalized_to_non_negative_integers(): void
    {
        $result = ServerService::normalizeTrafficReport([
            7 => [1024, 2048],
            '8' => ['0', '99'],
        ]);

        $this->assertSame([7 => [1024, 2048], 8 => [0, 99]], $result);
    }

    public function test_empty_report_is_valid_and_means_nothing_to_credit(): void
    {
        $this->assertSame([], ServerService::normalizeTrafficReport([]));
    }

    public static function invalidReports(): array
    {
        return [
            'negative upload' => [['1' => [-1, 5]]],
            'negative download' => [['1' => [5, -1]]],
            'float traffic' => [['1' => [1.5, 2]]],
            'numeric float' => [['1' => [1.0, 2]]],
            'scientific notation' => [['1' => ['1e3', 2]]],
            'boolean traffic' => [['1' => [true, 2]]],
            'non numeric traffic' => [['1' => ['abc', 2]]],
            'negative uid' => [['-1' => [1, 2]]],
            'zero uid' => [['0' => [1, 2]]],
            'non numeric uid' => [['abc' => [1, 2]]],
            'wrong tuple length' => [['1' => [1, 2, 3]]],
            'scalar item' => [['1' => 42]],
            'mixed valid and invalid' => [['1' => [1, 2], '2' => [-3, 4]]],
        ];
    }

    #[DataProvider('invalidReports')]
    public function test_any_malformed_entry_rejects_the_whole_batch(array $report): void
    {
        $this->assertNull(ServerService::normalizeTrafficReport($report));
    }
}
