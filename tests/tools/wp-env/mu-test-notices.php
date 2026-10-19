<?php
/** ابزار آزمایش (فقط برای محیط آزمایشی): دو اعلان نمونه شبیه قالب و افزونه‌ی دیگر، مگر با ?no_notices=1. */
add_action('admin_notices', static function (): void {
    if (!empty($_GET['no_notices'])) {
        return;
    }
    echo '<div class="notice notice-error is-dismissible"><p><strong>لایسنس قالب فعال نیست.</strong> برای دریافت به‌روزرسانی‌ها لایسنس را وارد کنید.</p></div>';
    echo '<div class="notice notice-warning"><p>یک افزونه‌ی دیگر نیاز به به‌روزرسانی دارد.</p></div>';
});
