<?php

defined('ABSPATH') || exit;

/**
 * گزارش فنی برای پشتیبان: آخرین رویدادهای مهم (مثل علت واقعی ساخته‌نشدن یک
 * تنوع) در یک گزینه‌ی غیرautoload نگه داشته می‌شود. مشتری چیزی از آن نمی‌بیند؛
 * پشتیبان با `wp hci log` یا از گزینه‌ی hci_tech_log آن را می‌خواند.
 */
final class HCI_Log {
    public const OPTION = 'hci_tech_log';
    private const MAX_ENTRIES = 100;

    /** @param array<string,mixed> $context */
    public static function add(string $event, array $context = array()): void {
        try {
            $entries = get_option(self::OPTION, array());
            $entries = is_array($entries) ? $entries : array();
            $entries[] = array(
                'time' => gmdate('Y-m-d H:i:s'),
                'event' => $event,
                'context' => $context,
            );
            if (count($entries) > self::MAX_ENTRIES) {
                $entries = array_slice($entries, -self::MAX_ENTRIES);
            }
            update_option(self::OPTION, $entries, false);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('[HCI] ' . $event . ' ' . (string) wp_json_encode($context, JSON_UNESCAPED_UNICODE)); // فقط در حالت اشکال‌زدایی
            }
        } catch (Throwable $e) {
            // ثبت گزارش هرگز نباید ورود محصول را خراب کند.
        }
    }

    /** @return array<int,array{time:string,event:string,context:array}> */
    public static function all(): array {
        $entries = get_option(self::OPTION, array());
        return is_array($entries) ? array_values($entries) : array();
    }

    public static function clear(): void {
        delete_option(self::OPTION);
    }
}
