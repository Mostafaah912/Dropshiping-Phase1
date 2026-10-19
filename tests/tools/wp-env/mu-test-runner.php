<?php
/** ابزار آزمایش (فقط محیط آزمایشی Playground؛ در بسته‌ی ارسالی نیست): اجرای اسکریپت‌های آزمایشی داخل وردپرس واقعی. */
if (!defined('HMW_ALLOW_INSECURE_HTTP')) {
    define('HMW_ALLOW_INSECURE_HTTP', true); // مبدا آزمایشی روی http کار کند
}
add_action('init', static function (): void {
    if (!isset($_GET['hci_run'])) {
        return;
    }
    if (!current_user_can('manage_options')) {
        wp_die('login required');
    }
    $file = __DIR__ . '/scripts/' . basename((string) $_GET['hci_run']) . '.php';
    if (!is_file($file)) {
        wp_die('missing script');
    }
    header('Content-Type: text/plain; charset=utf-8');
    include $file;
    exit;
}, 99);
