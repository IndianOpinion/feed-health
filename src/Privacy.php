<?php

declare(strict_types=1);

namespace IndianOpinion\FeedHealth;

/**
 * Personal data export and erasure (Tools, Export Personal Data and Erase
 * Personal Data). The only personal data the plugin keeps is in the event
 * log: the user id of a staff member who acted on a feed, and the message
 * and details of that event, which can name the addresses a test alert
 * went to.
 *
 * Export lists every event row with the user's id. Erasure keeps the row,
 * so the feed's history still shows that something happened, but removes
 * the user id, the message and the details.
 */
final class Privacy
{
    public const KEY = 'feed-health';
    public const PAGE = 100;
    public const ERASED = 'Removed at a personal data erasure request.';

    public function __construct(private Repository $repository)
    {
    }

    public function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'exporters'], 10, 1);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'erasers'], 10, 1);
    }

    /**
     * @param mixed $exporters
     * @return mixed
     */
    public function exporters($exporters)
    {
        if (!is_array($exporters)) {
            return $exporters;
        }
        $exporters[self::KEY] = ['exporter_friendly_name' => 'Feed health', 'callback' => [$this, 'export']];

        return $exporters;
    }

    /**
     * @param mixed $erasers
     * @return mixed
     */
    public function erasers($erasers)
    {
        if (!is_array($erasers)) {
            return $erasers;
        }
        $erasers[self::KEY] = ['eraser_friendly_name' => 'Feed health', 'callback' => [$this, 'erase']];

        return $erasers;
    }

    /**
     * @return array{data: list<array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $userId = self::userId($email);
        if ($userId === 0) {
            return ['data' => [], 'done' => true];
        }
        $page = max(1, $page);
        $rows = $this->repository->events(['user_id' => $userId], self::PAGE, ($page - 1) * self::PAGE);
        $items = [];
        foreach ($rows as $row) {
            $data = [
                ['name' => 'Time', 'value' => gmdate('Y-m-d H:i:s', (int) $row['created_at']) . ' UTC'],
                ['name' => 'Kind', 'value' => (string) $row['kind']],
                ['name' => 'Message', 'value' => (string) ($row['message'] ?? '')],
            ];
            if (($row['feed_id'] ?? null) !== null) {
                $data[] = ['name' => 'Feed id', 'value' => (string) $row['feed_id']];
            }
            if (($row['data'] ?? null) !== null && $row['data'] !== '') {
                $data[] = ['name' => 'Details', 'value' => (string) $row['data']];
            }
            $items[] = [
                'group_id' => self::KEY,
                'group_label' => 'Feed health',
                'group_description' => 'Actions you took on monitored news feeds.',
                'item_id' => self::KEY . '-event-' . (string) $row['id'],
                'data' => $data,
            ];
        }

        return ['data' => $items, 'done' => count($rows) < self::PAGE];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $userId = self::userId($email);
        if ($userId === 0) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }
        $changed = $this->repository->anonymiseUserEvents($userId, self::ERASED);

        return ['items_removed' => $changed > 0, 'items_retained' => false, 'messages' => [], 'done' => true];
    }

    private static function userId(string $email): int
    {
        if (!function_exists('get_user_by')) {
            return 0;
        }
        $user = get_user_by('email', $email);

        return $user instanceof \WP_User ? (int) $user->ID : 0;
    }
}
