<?php

declare(strict_types=1);

namespace IndianOpinion\FeedHealth\Tests\Unit;

use IndianOpinion\FeedHealth\Privacy;
use IndianOpinion\FeedHealth\Storage\Schema;
use IndianOpinion\FeedHealth\Tests\Support\TestCase;

/**
 * Event rows that carry a user id are exported and erased through the
 * WordPress personal data tools (#19).
 */
final class PrivacyTest extends TestCase
{
    private const EMAIL = 'editor@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->boot();
        \WpStub::$users = [self::EMAIL => 5, 'other@example.test' => 6];
        $repo = $this->plugin->repository;
        $now = $this->clock->now();
        $repo->addEvent($now, 'operator', 'Daily News: muted', 3, 5);
        $repo->addEvent($now + 1, 'operator', 'test alert sent: email: sent to editor@example.test', null, 5, null, 0, ['channel' => 'email']);
        $repo->addEvent($now + 2, 'operator', 'Other: muted', 4, 6);
        $repo->addEvent($now + 3, 'check', 'check done', null, null);
    }

    /** @return array<string, mixed> */
    private function tool(string $filter, string $key): array
    {
        $tools = apply_filters($filter, []);
        self::assertIsArray($tools);
        self::assertArrayHasKey($key, $tools);

        return $tools[$key];
    }

    public function testExporterListsOnlyTheUsersEvents(): void
    {
        $exporter = $this->tool('wp_privacy_personal_data_exporters', Privacy::KEY);
        self::assertSame('Feed health', $exporter['exporter_friendly_name']);
        $result = ($exporter['callback'])(self::EMAIL, 1);
        self::assertTrue($result['done']);
        self::assertCount(2, $result['data']);
        $text = (string) json_encode($result['data']);
        self::assertStringContainsString('Daily News: muted', $text);
        self::assertStringContainsString('sent to editor@example.test', $text);
        self::assertStringContainsString('channel', $text, 'details are exported');
        self::assertStringNotContainsString('Other: muted', $text);
        self::assertSame('feed-health', $result['data'][0]['group_id']);

        self::assertSame(['data' => [], 'done' => true], ($exporter['callback'])('nobody@example.test', 1));
    }

    public function testExportPagesThroughLongHistories(): void
    {
        for ($i = 0; $i < Privacy::PAGE; $i++) {
            $this->plugin->repository->addEvent($this->clock->now() + 10 + $i, 'operator', 'x ' . $i, null, 5);
        }
        $privacy = new Privacy($this->plugin->repository);
        $first = $privacy->export(self::EMAIL, 1);
        self::assertCount(Privacy::PAGE, $first['data']);
        self::assertFalse($first['done']);
        $second = $privacy->export(self::EMAIL, 2);
        self::assertCount(2, $second['data']);
        self::assertTrue($second['done']);
    }

    public function testEraserClearsUserIdMessageAndDetails(): void
    {
        $eraser = $this->tool('wp_privacy_personal_data_erasers', Privacy::KEY);
        $result = ($eraser['callback'])(self::EMAIL, 1);
        self::assertSame(['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true], $result);

        $rows = $this->rows(Schema::EVENTS);
        self::assertSame([], array_filter($rows, static fn (array $r): bool => $r['user_id'] === 5));
        $text = (string) json_encode($rows);
        self::assertStringNotContainsString('editor@example.test', $text);
        self::assertStringNotContainsString('Daily News: muted', $text);
        self::assertStringContainsString('Other: muted', $text, 'other users are untouched');
        self::assertStringContainsString('check done', $text);
        self::assertCount(2, array_filter($rows, static fn (array $r): bool => $r['message'] === Privacy::ERASED && $r['data'] === null));

        self::assertSame(['data' => [], 'done' => true], (new Privacy($this->plugin->repository))->export(self::EMAIL, 1));
        self::assertFalse((new Privacy($this->plugin->repository))->erase(self::EMAIL, 1)['items_removed'], 'nothing left');
    }
}
