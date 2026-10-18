<?php

defined('ABSPATH') || exit;

/**
 * حذف «خط»هایی از توضیح کوتاه که نام برند هی‌مد دارند (فروشگاه هی‌مد، Hey Mode، heymode.ir، …).
 * «خط» = یک بلوک HTML (p، li، div، h1…h6، td، th) یا بخش بین دو br. اگر li حذف شود و فهرست خالی بماند،
 * خودِ فهرست هم حذف می‌شود. فقط روی توضیح کوتاه اعمال می‌شود؛ نام محصول هرگز تغییر نمی‌کند.
 *
 * تطبیق روی متن نرمال‌شده است (ی/ک عربی، نیم‌فاصله، فاصله‌ی غیرشکن، کشیده، حروف بزرگ و کوچک) و با مرز کلمه،
 * پس «محصولات های مد روز»، «ماهی مد»، «مدل» و «مدیریت» هرگز تطبیق نمی‌خورند.
 */
final class HCI_Brand_Filter {
    private const BLOCKS = array('p', 'li', 'ul', 'ol', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'td', 'th', 'tr', 'table', 'tbody', 'thead', 'blockquote', 'section');
    private const WRAP_ID = 'hci-brand-root';

    /**
     * فهرست اصطلاح‌ها (الگوی regex روی متن نرمال‌شده، بدون مرز کلمه). برای افزودن: فیلتر hci_brand_terms.
     * نرمال‌سازی قبل از تطبیق، نیم‌فاصله و کشیده را حذف و فاصله‌ها را یکی می‌کند.
     *
     * @return string[]
     */
    public static function terms(): array {
        $terms = array(
            'هی\s*مد',               // هی مد، هی‌مد، هیمد، هي مد، هـی‌مـد (پس از نرمال‌سازی)
            'hey[\s_\-]*mode',       // Hey Mode، HeyMode، hey-mode، heymode (و دامنه‌ها: heymode.ir، wholesale.heymode.ir)
        );
        if (function_exists('apply_filters')) {
            $terms = (array) apply_filters('hci_brand_terms', $terms);
        }
        return array_values(array_filter(array_map('strval', $terms), static fn (string $t): bool => $t !== ''));
    }

    /** نرمال‌سازی برای تطبیق: HTML entity، ی/ک عربی، کشیده، نیم‌فاصله و فاصله‌های ویژه، حروف کوچک. */
    public static function normalize(string $text): string {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strtr($text, array('ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ـ' => '', "\u{200C}" => '', "\u{200D}" => '', "\u{200E}" => '', "\u{200F}" => '', "\u{FEFF}" => ''));
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text); // اعراب
        $text = (string) preg_replace('/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u', ' ', $text);
        return mb_strtolower($text, 'UTF-8');
    }

    /** آیا متن (یا HTML) نام برند دارد؟ */
    public static function contains_brand(string $text): bool {
        $norm = self::normalize($text);
        foreach (self::terms() as $term) {
            if (preg_match('/(?<![\p{L}\p{N}])(?:' . $term . ')(?![\p{L}\p{N}])/u', $norm) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{html:string,removed:string[]} removed: متن ساده‌ی خط‌های حذف‌شده
     */
    public static function filter(string $html): array {
        if ($html === '' || !self::contains_brand($html)) {
            return array('html' => $html, 'removed' => array());
        }
        if (!class_exists('DOMDocument')) {
            return array('html' => $html, 'removed' => array());
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="' . self::WRAP_ID . '">' . $html . '</div></body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $dom->getElementById(self::WRAP_ID);
        if (!$root) {
            return array('html' => $html, 'removed' => array());
        }
        $removed = array();
        self::process($root, $removed);
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }
        return array('html' => trim($out), 'removed' => $removed);
    }

    private static function is_block(DOMNode $node): bool {
        return $node instanceof DOMElement && in_array(strtolower($node->nodeName), self::BLOCKS, true);
    }

    private static function node_html(DOMNode $node): string {
        return $node->ownerDocument->saveHTML($node);
    }

    private static function plain(string $html): string {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** آیا بلوک هنوز محتوایی (متن یا رسانه) دارد؟ */
    private static function has_content(DOMNode $node): bool {
        if (trim(str_replace("\u{00A0}", ' ', $node->textContent)) !== '') {
            return true;
        }
        if ($node instanceof DOMElement) {
            foreach (array('img', 'video', 'audio', 'iframe') as $tag) {
                if ($node->getElementsByTagName($tag)->length > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param string[] $removed */
    private static function process(DOMElement $container, array &$removed): void {
        $segment = array();   // گره‌های درون‌خطی پشت‌سرهم
        $children = iterator_to_array($container->childNodes);
        $flush = function (?DOMNode $terminator) use (&$segment, &$removed): void {
            if ($segment) {
                $html = '';
                foreach ($segment as $n) { $html .= self::node_html($n); }
                if (self::contains_brand($html)) {
                    $text = self::plain($html);
                    if ($text !== '') { $removed[] = $text; }
                    foreach ($segment as $n) { $n->parentNode->removeChild($n); }
                    if ($terminator && $terminator->parentNode) { $terminator->parentNode->removeChild($terminator); }
                }
            }
            $segment = array();
        };
        foreach ($children as $child) {
            if ($child instanceof DOMElement && strtolower($child->nodeName) === 'br') {
                $flush($child);
                continue;
            }
            if (self::is_block($child)) {
                $flush(null);
                $before = count($removed);
                self::process($child, $removed);
                if (count($removed) > $before && !self::has_content($child)) {
                    $child->parentNode->removeChild($child);
                }
                continue;
            }
            $segment[] = $child;
        }
        $flush(null);
    }
}
