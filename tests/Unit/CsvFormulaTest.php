<?php

declare(strict_types=1);

namespace IndianOpinion\FeedHealth\Tests\Unit;

use IndianOpinion\FeedHealth\Admin\Dashboard;
use IndianOpinion\FeedHealth\Cli\Command;
use IndianOpinion\FeedHealth\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Formula cells are neutralised in every text column of the CSV exports,
 * including when the formula character follows leading spaces (#21).
 */
final class CsvFormulaTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function cells(): array
    {
        return [
            'equals' => ['=2+5', "'=2+5"],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'plus' => ['+2+5', "'+2+5"],
            'minus' => ['-2+5', "'-2+5"],
            'space then equals' => [' =2+5', "' =2+5"],
            'spaces then at' => ['   @2+5', "'   @2+5"],
            'tab' => ["\t=2+5", "'\t=2+5"],
            'carriage return' => ["\r=2+5", "'\r=2+5"],
            'newline then equals' => ["\n=2+5", "'\n=2+5"],
            'no-break space then equals' => ["\u{00A0}=2+5", "'\u{00A0}=2+5"],
            'ideographic space then plus' => ["\u{3000}+2", "'\u{3000}+2"],
            'plain text' => ['Daily News', 'Daily News'],
            'formula char later' => ['News = good', 'News = good'],
            'empty' => ['', ''],
            'spaces only' => ['   ', '   '],
            'invalid utf-8 then equals' => [" \xff=1", " \xff=1"],
            'invalid utf-8 space equals' => ["\xff", "\xff"],
        ];
    }

    #[DataProvider('cells')]
    public function testCell(string $in, string $out): void
    {
        self::assertSame($out, Dashboard::cell($in));
    }

    public function testAdminExportGuardsEveryTextColumn(): void
    {
        $row = [
            'label' => ' =2+5+LABEL', 'adapter' => '=2+5+ADAPTER', 'feed_key' => ' @KEY', 'url' => '+2+5+URL',
            'status' => '-STATUS', 'reason' => ' =2+5+REASON', 'last_attempt' => null, 'last_success' => null,
            'last_http_status' => null, 'attempts_24h' => 0, 'failures_24h' => 0, 'yield_today' => 0, 'yield_7d' => 0,
            'dup_rate_7d' => null, 'newest_published_age' => null, 'last_new_age' => null,
        ];
        $csv = (new Dashboard($this->plugin))->csv([$row]);
        $lines = array_values(array_filter(explode("\n", $csv)));
        $cells = str_getcsv($lines[1], ',', '"', '\\');
        foreach (array_slice($cells, 0, 6) as $i => $cell) {
            self::assertStringStartsWith("'", $cell, 'column ' . $i . ': ' . $cell);
        }
    }

    public function testCliCsvGuardsSpacePrefixedLabelAndReason(): void
    {
        $this->boot();
        $this->fetch('s', 'ok', ['feed_label' => ' =2+5+SPACELABEL']);
        $this->plugin->checker->run();
        \WP_CLI::$out = [];
        (new Command($this->plugin))->status([], ['format' => 'csv']);
        self::assertStringContainsString("' =2+5+SPACELABEL", implode("\n", \WP_CLI::$out));

        \WP_CLI::$out = [];
        (new Command($this->plugin))->status([], ['format' => 'table']);
        self::assertStringNotContainsString("' =2+5", implode("\n", \WP_CLI::$out), 'the table shows the text as stored');
    }
}
