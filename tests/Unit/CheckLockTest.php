<?php

declare(strict_types=1);

namespace IndianOpinion\FeedHealth\Tests\Unit;

use IndianOpinion\FeedHealth\Checker;
use IndianOpinion\FeedHealth\Tests\Support\TestCase;

/**
 * The check lock carries an owner token, so a run that overran the limit
 * and was taken over cannot release the new run's lock (#17).
 */
final class CheckLockTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    public function testOverrunRunDoesNotReleaseTheTakeoverLock(): void
    {
        $a = $this->plugin->checker;
        $b = clone $a;
        $c = clone $a;

        self::assertTrue(self::call($a, 'lock'));
        $aValue = get_option(Checker::LOCK_OPTION);
        self::assertIsString($aValue);
        self::assertMatchesRegularExpression('/^\d+:[0-9a-f]{16}$/', $aValue);

        $this->clock->advance(Checker::LOCK_LIMIT + 1);
        self::assertTrue(self::call($b, 'lock'), 'an expired lock is taken over');
        $bValue = get_option(Checker::LOCK_OPTION);
        self::assertNotSame($aValue, $bValue);

        self::call($a, 'unlock');
        self::assertSame($bValue, get_option(Checker::LOCK_OPTION), 'the takeover lock survives');
        self::assertNotSame([], array_filter(
            $this->events('check'),
            static fn (array $e): bool => $e['message'] === 'check lock was taken over before this run finished'
        ));
        self::assertFalse(self::call($c, 'lock'), 'a third run is refused while the second holds the lock');

        self::call($b, 'unlock');
        self::assertFalse(get_option(Checker::LOCK_OPTION));
    }

    public function testBareTimestampFromEarlierVersionIsStillRead(): void
    {
        add_option(Checker::LOCK_OPTION, (string) $this->clock->now(), '', false);
        self::assertFalse(self::call($this->plugin->checker, 'lock'));
        $this->clock->advance(Checker::LOCK_LIMIT);
        self::assertTrue(self::call($this->plugin->checker, 'lock'));
        self::call($this->plugin->checker, 'unlock');
        self::assertFalse(get_option(Checker::LOCK_OPTION));
    }

    public function testDatabasePathUsesAtomicStatementsAndAConditionalDelete(): void
    {
        $wpdb = new class extends \wpdb {
            public string $options = 'wp_options';
        };
        // INSERT IGNORE finds a row; the takeover UPDATE wins; the DELETE
        // finds the row changed (taken over again).
        $wpdb->scripted = [0, 1, 0];
        $GLOBALS['wpdb'] = $wpdb;
        $checker = $this->plugin->checker;

        self::assertTrue(self::call($checker, 'lock'));
        self::call($checker, 'unlock');

        self::assertCount(3, $wpdb->queries);
        self::assertStringStartsWith('INSERT IGNORE INTO `wp_options`', $wpdb->queries[0]);
        $cutoff = $this->clock->now() - Checker::LOCK_LIMIT;
        self::assertStringContainsString("CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= " . $cutoff, $wpdb->queries[1]);
        self::assertMatchesRegularExpression("/^DELETE FROM `wp_options` WHERE option_name = 'feed_health_lock' AND option_value = '\\d+:[0-9a-f]{16}'$/", $wpdb->queries[2]);
        self::assertNotSame([], array_filter(
            $this->events('check'),
            static fn (array $e): bool => $e['message'] === 'check lock was taken over before this run finished'
        ));
    }

    public function testDatabasePathRefusesWhenTheLockIsLive(): void
    {
        $wpdb = new class extends \wpdb {
            public string $options = 'wp_options';
        };
        $wpdb->scripted = [0, 0];
        $GLOBALS['wpdb'] = $wpdb;
        self::assertFalse(self::call($this->plugin->checker, 'lock'));
        self::call($this->plugin->checker, 'unlock');
        self::assertCount(2, $wpdb->queries, 'unlock without the lock runs no query');
    }

    private static function call(Checker $checker, string $method): mixed
    {
        return (new \ReflectionMethod(Checker::class, $method))->invoke($checker);
    }
}
