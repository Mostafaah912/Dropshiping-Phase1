<?php
/**
 * اعلان‌های وردپرس (از افزونه‌ها و قالب‌های دیگر) را در صفحه‌های هی‌مد در یک نوار بسته‌شونده جمع می‌کند.
 * هیچ اعلانی حذف یا خاموش نمی‌شود؛ فقط جمع می‌شود. پیام‌های خودِ هی‌مد (کلاس hci-notice) بیرون از نوار می‌مانند.
 */
if (!defined('ABSPATH')) {
    exit;
}

final class HCI_Notices {
    private static bool $capturing = false;
    private static string $html = '';
    private static bool $rendered = false;

    public static function init(): void {
        // مهم: بافر باید درست قبل از چاپ اعلان‌ها شروع شود، نه زودتر. وردپرس بعد از in_admin_header ساختار
        // #wpbody و #wpbody-content را چاپ می‌کند و اگر آن را هم بگیریم، ساختار صفحه به‌هم می‌ریزد.
        add_action('admin_notices', array(__CLASS__, 'start'), PHP_INT_MIN);
        add_action('all_admin_notices', array(__CLASS__, 'stop'), 99999);
        add_action('admin_footer', array(__CLASS__, 'flush_leftover'), 0);
    }

    public static function is_our_page(): bool {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        return $page !== '' && strpos($page, 'heymode-client-importer') === 0;
    }

    public static function start(): void {
        if (!self::is_our_page() || self::$capturing) {
            return;
        }
        self::$capturing = true;
        ob_start();
    }

    public static function stop(): void {
        if (!self::$capturing) {
            return;
        }
        self::$capturing = false;
        self::$html = (string) ob_get_clean();
    }

    /** اگر صفحه نوار را چاپ نکرد، اعلان‌ها گم نشوند. */
    public static function flush_leftover(): void {
        if (self::$html !== '' && !self::$rendered) {
            echo self::$html; // phpcs:ignore WordPress.Security.EscapeOutput
            self::$html = '';
        }
    }

    /**
     * خروجی اعلان‌ها را به تکه‌های سطح‌بالا می‌شکند.
     *
     * @return array{foreign:string[],own:string[]}
     */
    public static function split(string $html): array {
        $foreign = array();
        $own = array();
        $depth = 0;
        $start = 0;
        $pos = 0;
        $len = strlen($html);
        while ($pos < $len && preg_match('#</?div\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $tag = $m[0][0];
            $at = $m[0][1];
            if ($depth === 0) {
                $before = substr($html, $start, $at - $start);
                if (trim($before) !== '') {
                    $foreign[] = trim($before);
                }
                $start = $at;
            }
            $pos = $at + strlen($tag);
            if ($tag[1] === '/') {
                $depth = max(0, $depth - 1);
                if ($depth === 0) {
                    $chunk = substr($html, $start, $pos - $start);
                    if (preg_match('#^<div\b[^>]*class=["\'][^"\']*\bhci-notice\b#i', $chunk)) {
                        $own[] = $chunk;
                    } else {
                        $foreign[] = $chunk;
                    }
                    $start = $pos;
                }
            } else {
                $depth++;
            }
        }
        $rest = substr($html, $start);
        if (trim($rest) !== '') {
            $foreign[] = trim($rest);
        }
        return array('foreign' => $foreign, 'own' => $own);
    }

    private static function open_tag(string $chunk): string {
        return preg_match('#^<div\b[^>]*>#i', $chunk, $m) ? $m[0] : '';
    }

    public static function is_notice(string $chunk): bool {
        return (bool) preg_match('#class=["\'][^"\']*\b(notice|updated|error|update-nag)\b#i', self::open_tag($chunk));
    }

    public static function severity(string $chunk): string {
        $tag = self::open_tag($chunk);
        if (preg_match('#class=["\'][^"\']*\b(notice-error|error)\b#i', $tag)) {
            return 'error';
        }
        if (preg_match('#class=["\'][^"\']*\b(notice-warning|update-nag)\b#i', $tag)) {
            return 'warning';
        }
        return 'info';
    }

    /** وردپرس (common.js) اعلان‌های بدون کلاس inline را از جایشان برمی‌دارد؛ این کلاس جلوی آن را می‌گیرد. */
    public static function keep_in_place(string $chunk): string {
        if (!self::is_notice($chunk)) {
            return $chunk;
        }
        $tag = self::open_tag($chunk);
        if (preg_match('#class=["\'][^"\']*\binline\b#i', $tag)) {
            return $chunk;
        }
        $new = preg_replace('#class=(["\'])#i', 'class=$1inline ', $tag, 1);
        return $new . substr($chunk, strlen($tag));
    }

    /** خروجی ذخیره‌شده را (فقط بیرون‌ریز اعلان‌های خود هی‌مد) برمی‌گرداند و نوار را می‌سازد. */
    public static function render_bar(?string $html = null): string {
        $html = $html ?? self::$html;
        self::$rendered = true;
        self::$html = '';
        if (trim($html) === '') {
            return '';
        }
        $parts = self::split($html);
        $count = 0;
        $errors = 0;
        $warnings = 0;
        $items = array();
        foreach ($parts['foreign'] as $chunk) {
            if (self::is_notice($chunk)) {
                $count++;
                $sev = self::severity($chunk);
                $errors += $sev === 'error' ? 1 : 0;
                $warnings += $sev === 'warning' ? 1 : 0;
            }
            $items[] = self::keep_in_place($chunk);
        }
        $out = implode('', $parts['own']);
        if ($items === array()) {
            return $out;
        }
        $sig = md5(implode('', $items));
        $label = 'اعلان‌های سایت' . ($count > 0 ? ' (' . HCI_UI::digits((string) $count) . ')' : '');
        $out .= '<section class="hci-notices" data-hci-notices data-sig="' . esc_attr($sig) . '" aria-label="اعلان‌های سایت">';
        $out .= '<details class="hci-notices__box"><summary class="hci-notices__bar">';
        $out .= HCI_UI::icon('notifications_active') . '<span class="hci-notices__label" data-hci-notices-label>' . esc_html($label) . '</span>';
        if ($errors > 0) {
            $out .= '<span class="hci-notices__flag hci-notices__flag--error">' . HCI_UI::icon('error') . esc_html(HCI_UI::digits((string) $errors) . ' خطا') . '</span>';
        }
        if ($warnings > 0) {
            $out .= '<span class="hci-notices__flag hci-notices__flag--warn">' . HCI_UI::icon('warning') . esc_html(HCI_UI::digits((string) $warnings) . ' هشدار') . '</span>';
        }
        $out .= '<span class="hci-notices__flag hci-notices__flag--new" data-hci-notices-new hidden>جدید</span>';
        $out .= '<span class="hci-notices__chev" aria-hidden="true">' . HCI_UI::icon('expand_more') . '</span>';
        $out .= '</summary><div class="hci-notices__list" data-hci-notices-list>' . implode('', $items) . '</div></details></section>';
        return $out;
    }
}
