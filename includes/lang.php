<?php
/**
 * Multi-language support: Gujarati (gu), Hindi (hi), English (en).
 * All text lives in lang/<code>.php. t('key', ['n' => 5]) replaces the "{n}" placeholder.
 */
const LANGS = ['gu' => 'ગુજરાતી', 'hi' => 'हिन्दी', 'en' => 'English'];

function current_lang(): string {
    if (!empty($GLOBALS['__lang_force'])) return (string)$GLOBALS['__lang_force'];   // e.g. the e-mailed backup is made in English
    static $l = null;
    if ($l !== null) return $l;
    $c = $_SESSION['lang'] ?? ($_COOKIE['lang'] ?? DEFAULT_LANG);
    return $l = (is_string($c) && isset(LANGS[$c])) ? $c : DEFAULT_LANG;
}

function lang_dict(string $code): array {
    static $cache = [];
    if (!isset($cache[$code])) $cache[$code] = require __DIR__ . '/../lang/' . $code . '.php';
    return $cache[$code];
}

function t(string $key, array $params = []): string {
    $s = lang_dict(current_lang())[$key] ?? lang_dict('en')[$key] ?? $key;
    foreach ($params as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
    return $s;
}

/** For browser JS: keys with these prefixes (with English fallback) */
function lang_js(): array {
    $prefixes = ['js.', 'status.', 'pay.', 'th.', 'common.', 'sum.', 'sales.', 'rec.', 'api.', 'err.'];
    $match = function (string $k) use ($prefixes): bool { foreach ($prefixes as $p) if (strpos($k, $p) === 0) return true; return false; };
    $out = [];
    foreach (lang_dict('en') as $k => $v) if ($match($k)) $out[$k] = $v;
    foreach (lang_dict(current_lang()) as $k => $v) if ($match($k)) $out[$k] = $v;
    return $out;
}

/** Language switch link (returns to the same page) */
function lang_url(string $code): string {
    return url('lang.php') . '?set=' . $code . '&next=' . urlencode($_SERVER['REQUEST_URI'] ?? '/');
}

/** "16 Nov 2026, 11:53 AM" — month name in the selected language */
function fmt_dt(int $ts, bool $withYear = true): string {
    return date('d', $ts) . ' ' . t('month.' . (int)date('n', $ts)) . ($withYear ? ' ' . date('Y', $ts) : '') . ', ' . date('h:i A', $ts);
}
function fmt_date(int $ts): string { return date('d', $ts) . ' ' . t('month.' . (int)date('n', $ts)) . ' ' . date('Y', $ts); }
