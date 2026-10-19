<?php
$f = WP_CONTENT_DIR . '/debug.log';
echo is_file($f) ? file_get_contents($f) : "(no debug.log)\n";
