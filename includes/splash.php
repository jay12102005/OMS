<?php
/* Per-event splash picture.
 * The main admin uploads a PNG (no background) when creating an event (or later, on the event card). The picture is stored as
 * uploads/splash/event_<id>.png and the splash page shows it above the Bhakti logo. The page colour is picked AUTOMATICALLY from the
 * picture: a soft, pleasant colour that contrasts with the picture's edge colours and, before anything else, keeps the dark blue
 * Bhakti logo clearly readable (a colour in which the logo would melt away can never be chosen). No database change: the colours are
 * kept in event_settings (keys splash_bg1 / splash_bg2 / splash_ink). */

const SPLASH_MAX_BYTES = 6291456;       // 6 MB upload
const SPLASH_MAX_SIDE  = 4096;          // px, larger pictures are refused (memory)
const SPLASH_STORE_W   = 1600;          // px, larger pictures are shrunk when saved
const SPLASH_LOGO_MIN  = 4.6;           // minimum contrast between the page colour and the dark blue Bhakti logo

function splash_dir(): string { return __DIR__ . '/../uploads/splash'; }
function splash_file(int $eid): string { return splash_dir() . '/event_' . $eid . '.png'; }
function splash_has(int $eid): bool { return $eid > 0 && is_file(splash_file($eid)); }
function splash_url(int $eid): string { return url('uploads/splash/event_' . $eid . '.png') . '?v=' . (int)@filemtime(splash_file($eid)); }

/* ---------- colour maths ---------- */
function sp_lin(float $c): float { $c /= 255; return $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4); }
function sp_lum(array $rgb): float { return 0.2126 * sp_lin($rgb[0]) + 0.7152 * sp_lin($rgb[1]) + 0.0722 * sp_lin($rgb[2]); }
function sp_contrast(array $a, array $b): float { $x = sp_lum($a); $y = sp_lum($b); if ($x < $y) { [$x, $y] = [$y, $x]; } return ($x + 0.05) / ($y + 0.05); }
function sp_hsl2rgb(float $h, float $s, float $l): array {
    $h = fmod(fmod($h, 360) + 360, 360) / 360; $s = max(0, min(1, $s)); $l = max(0, min(1, $l));
    if ($s == 0) { $v = (int)round($l * 255); return [$v, $v, $v]; }
    $q = $l < .5 ? $l * (1 + $s) : $l + $s - $l * $s; $p = 2 * $l - $q;
    $f = function ($t) use ($p, $q) { if ($t < 0) $t += 1; if ($t > 1) $t -= 1; if ($t < 1 / 6) return $p + ($q - $p) * 6 * $t; if ($t < .5) return $q; if ($t < 2 / 3) return $p + ($q - $p) * (2 / 3 - $t) * 6; return $p; };
    return [(int)round($f($h + 1 / 3) * 255), (int)round($f($h) * 255), (int)round($f($h - 1 / 3) * 255)];
}
function sp_rgb2hsl(array $c): array {
    [$r, $g, $b] = [$c[0] / 255, $c[1] / 255, $c[2] / 255]; $mx = max($r, $g, $b); $mn = min($r, $g, $b); $l = ($mx + $mn) / 2;
    if ($mx == $mn) return [0.0, 0.0, $l];
    $d = $mx - $mn; $s = $l > .5 ? $d / (2 - $mx - $mn) : $d / ($mx + $mn);
    $h = $mx == $r ? ($g - $b) / $d + ($g < $b ? 6 : 0) : ($mx == $g ? ($b - $r) / $d + 2 : ($r - $g) / $d + 4);
    return [$h * 60, $s, $l];
}
function sp_hex(array $c): string { return sprintf('#%02x%02x%02x', $c[0], $c[1], $c[2]); }

/* ---------- what is in a picture: edge colours (the ones that touch the page colour), main hue, transparency ---------- */
function sp_analyse($im): array {
    $w = imagesx($im); $h = imagesy($im); $k = min(1, 90 / max($w, $h)); $sw = max(1, (int)round($w * $k)); $sh = max(1, (int)round($h * $k));
    $s = imagecreatetruecolor($sw, $sh); imagealphablending($s, false); imagesavealpha($s, true);
    imagefill($s, 0, 0, imagecolorallocatealpha($s, 0, 0, 0, 127));
    imagecopyresampled($s, $im, 0, 0, 0, 0, $sw, $sh, $w, $h);
    $op = []; $tr = 0;
    for ($y = 0; $y < $sh; $y++) for ($x = 0; $x < $sw; $x++) {
        $c = imagecolorat($s, $x, $y); $a = ($c >> 24) & 0x7F;
        if ($a > 64) { $op[$y][$x] = null; $tr++; } else $op[$y][$x] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
    }
    imagedestroy($s);
    $edge = []; $all = []; $mass = 0;
    for ($y = 0; $y < $sh; $y++) for ($x = 0; $x < $sw; $x++) {
        $c = $op[$y][$x]; if ($c === null) continue;
        $bk = ($c[0] >> 5) . ',' . ($c[1] >> 5) . ',' . ($c[2] >> 5);
        $all[$bk] = ($all[$bk] ?? 0) + 1; $mass++;
        $touch = $x == 0 || $y == 0 || $x == $sw - 1 || $y == $sh - 1 || $op[$y][$x - 1] === null || $op[$y][$x + 1] === null || $op[$y - 1][$x] === null || $op[$y + 1][$x] === null;
        if ($touch) { $edge[$bk] = ($edge[$bk] ?? []); $edge[$bk][] = $c; }
    }
    $colour = function (array $list) { $n = count($list); $r = $g = $b = 0; foreach ($list as $c) { $r += $c[0]; $g += $c[1]; $b += $c[2]; } return [(int)round($r / $n), (int)round($g / $n), (int)round($b / $n)]; };
    // edge colour groups that matter (>= 10 % of the edge pixels)
    $edgeTotal = 0; foreach ($edge as $l) $edgeTotal += count($l);
    $edgeCols = [];
    foreach ($edge as $l) if ($edgeTotal && count($l) / $edgeTotal >= 0.10) $edgeCols[] = $colour($l);
    if (!$edgeCols && $edge) { uasort($edge, fn($p, $q) => count($q) <=> count($p)); $edgeCols[] = $colour(reset($edge)); }
    // main hue: the biggest group that has some colour in it
    $hue = null; arsort($all);
    foreach ($all as $bk => $n) { [$r, $g, $b] = array_map(fn($v) => $v * 32 + 16, explode(',', $bk)); [$hh, $ss, $ll] = sp_rgb2hsl([$r, $g, $b]); if ($ss > 0.18 && $ll > 0.08 && $ll < 0.92) { $hue = $hh; break; } }
    return ['edge' => $edgeCols, 'hue' => $hue, 'transp' => $mass ? $tr / ($mass + $tr) : 0, 'mass' => $mass];
}

/* the dark blue of the Bhakti logo (the colour that must never melt into the page colour) */
function sp_logo_blue(): array {
    static $c = null; if ($c !== null) return $c;
    $c = [13, 59, 142]; $f = __DIR__ . '/../assets/logo.png';
    if (!function_exists('imagecreatefrompng') || !is_file($f)) return $c;
    $im = @imagecreatefrompng($f); if (!$im) return $c;
    $w = imagesx($im); $h = imagesy($im); $k = min(1, 120 / max($w, $h)); $sw = max(1, (int)round($w * $k)); $sh = max(1, (int)round($h * $k));
    $s = imagecreatetruecolor($sw, $sh); imagealphablending($s, false); imagesavealpha($s, true); imagefill($s, 0, 0, imagecolorallocatealpha($s, 0, 0, 0, 127));
    imagecopyresampled($s, $im, 0, 0, 0, 0, $sw, $sh, $w, $h); imagedestroy($im);
    $r = $g = $b = $n = 0;
    for ($y = 0; $y < $sh; $y++) for ($x = 0; $x < $sw; $x++) { $p = imagecolorat($s, $x, $y); if ((($p >> 24) & 0x7F) > 40) continue; $q = [($p >> 16) & 255, ($p >> 8) & 255, $p & 255]; if (sp_lum($q) < 0.12) { $r += $q[0]; $g += $q[1]; $b += $q[2]; $n++; } }
    imagedestroy($s);
    if ($n > 20) $c = [(int)round($r / $n), (int)round($g / $n), (int)round($b / $n)];
    return $c;
}

/* ---------- pick the page colour ---------- */
function sp_pick(array $an): array {
    $logo = sp_logo_blue(); $logoHue = sp_rgb2hsl($logo)[0];
    $edge = $an['edge'] ?: [[128, 128, 128]];
    $base = $an['hue'] ?? 30.0;
    $best = null;
    $offs = [180, 150, 210, 120, 240, 0, 30, -30];            // opposite colour first, then close relatives
    foreach ($offs as $oi => $off) foreach ([.42, .55, .32] as $si => $sat) foreach ([.90, .86, .82, .78, .74, .70, .66, .62, .58, .54, .50] as $L) {
        $h = $base + $off;
        $c = sp_hsl2rgb($h, $sat, $L);
        $centre = sp_hsl2rgb($h, $sat, min(.96, $L + .04)); $rim = sp_hsl2rgb($h, min(1, $sat + .06), max(.3, $L - .06));
        $logoC = min(sp_contrast($centre, $logo), sp_contrast($rim, $logo), sp_contrast($c, $logo));
        if ($logoC < SPLASH_LOGO_MIN) continue;                 // the logo must stay clearly visible: hard rule
        $artC = 99; foreach ($edge as $e) $artC = min($artC, sp_contrast($centre, $e), sp_contrast($rim, $e), sp_contrast($c, $e));
        $hd = abs(fmod(abs($h - $logoHue), 360)); $hd = min($hd, 360 - $hd);
        $score = min($artC, 4.5) * 1.0 - $oi * 0.12 - $si * 0.05 - abs($L - .88) * 1.2 - ($hd < 25 ? 0.25 : 0);
        if ($best === null || $score > $best['score']) $best = ['score' => $score, 'h' => $h, 's' => $sat, 'l' => $L, 'c' => $centre, 'r' => $rim, 'artC' => $artC, 'logoC' => $logoC];
    }
    if ($best === null) { $best = ['h' => 40, 's' => .35, 'l' => .9, 'c' => [244, 238, 226], 'r' => [226, 214, 194], 'artC' => 1, 'logoC' => 9]; }
    $ink = sp_hsl2rgb($best['h'], .35, .28); for ($i = 0; $i < 6 && sp_contrast($ink, $best['c']) < 4.5; $i++) $ink = sp_hsl2rgb($best['h'], .35, .28 - ($i + 1) * .04);
    return ['bg1' => sp_hex($best['c']), 'bg2' => sp_hex($best['r']), 'ink' => sp_hex($ink), 'fx' => $best['artC'] < 3.0 ? '1' : '0', 'artC' => round($best['artC'], 2), 'logoC' => round($best['logoC'], 2)];
}

function sp_store(int $eid, array $th): void {
    $q = db()->prepare('INSERT INTO event_settings (event_id, k, v) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    foreach (['splash_bg1' => $th['bg1'], 'splash_bg2' => $th['bg2'], 'splash_ink' => $th['ink'], 'splash_fx' => $th['fx']] as $k => $v) $q->execute([$eid, $k, $v]);
}

/* ---------- colours picked by hand (left / right of the gradient) ---------- */
function sp_parse_hex($v): ?array {
    if (!is_string($v) || !preg_match('/^#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})$/', trim($v), $m)) return null;
    return [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
}
/** a colour in which the dark blue logo would melt away is lightened (just enough); returns [rgb, wasChanged] */
function sp_fix_colour(array $c): array {
    $logo = sp_logo_blue(); $ch = false; [$h, $s, $l] = sp_rgb2hsl($c);
    for ($i = 0; $i < 60 && sp_contrast($c, $logo) < SPLASH_LOGO_MIN; $i++) { $l += 0.015; $c = sp_hsl2rgb($h, $s, min(.98, $l)); $ch = true; }
    return [$c, $ch];
}
/** Saves the left / right colours chosen by hand. Returns true when a colour had to be lightened, null when the input is wrong */
function splash_set_colours(int $eid, $left, $right): ?bool {
    $l = sp_parse_hex($left); $r = sp_parse_hex($right); if (!$l || !$r || !splash_has($eid)) return null;
    [$l, $c1] = sp_fix_colour($l); [$r, $c2] = sp_fix_colour($r);
    $im = function_exists('imagecreatefrompng') ? @imagecreatefrompng(splash_file($eid)) : false; $fx = '0';
    if ($im) { $an = sp_analyse($im); imagedestroy($im); foreach ($an['edge'] as $e) if (min(sp_contrast($l, $e), sp_contrast($r, $e)) < 3.0) $fx = '1'; }
    $mid = [(int)(($l[0] + $r[0]) / 2), (int)(($l[1] + $r[1]) / 2), (int)(($l[2] + $r[2]) / 2)]; [$mh, $ms] = sp_rgb2hsl($mid);
    $ink = sp_hsl2rgb($mh, min(.4, $ms), .26); for ($i = 0; $i < 6 && min(sp_contrast($ink, $l), sp_contrast($ink, $r)) < 4.5; $i++) $ink = sp_hsl2rgb($mh, min(.4, $ms), .26 - ($i + 1) * .04);
    sp_store($eid, ['bg1' => sp_hex($l), 'bg2' => sp_hex($r), 'ink' => sp_hex($ink), 'fx' => $fx]);
    return $c1 || $c2;
}

/** Colours of an event's splash (read from event_settings; worked out from the picture again when they are missing). null = no picture */
function splash_theme(int $eid): ?array {
    if (!splash_has($eid)) return null;
    $ok = fn($v) => is_string($v) && preg_match('/^#[0-9a-f]{6}$/', $v);
    try {
        $q = db()->prepare("SELECT k, v FROM event_settings WHERE event_id = ? AND k IN ('splash_bg1','splash_bg2','splash_ink','splash_fx')"); $q->execute([$eid]);
        $m = []; foreach ($q->fetchAll() as $r) $m[$r['k']] = $r['v'];
        if ($ok($m['splash_bg1'] ?? null) && $ok($m['splash_bg2'] ?? null) && $ok($m['splash_ink'] ?? null) && in_array($m['splash_fx'] ?? null, ['0', '1'], true)) return ['bg1' => $m['splash_bg1'], 'bg2' => $m['splash_bg2'], 'ink' => $m['splash_ink'], 'fx' => $m['splash_fx']];
    } catch (Throwable $e) { /* event_settings missing: work it out below */ }
    $im = function_exists('imagecreatefrompng') ? @imagecreatefrompng(splash_file($eid)) : false;
    $th = $im ? sp_pick(sp_analyse($im)) : ['bg1' => '#efe7d8', 'bg2' => '#e2d6c0', 'ink' => '#5c4d36', 'fx' => '0'];
    if ($im) { imagedestroy($im); try { sp_store($eid, $th); } catch (Throwable $e) {} }
    return $th;
}

/** Checks an uploaded file; returns an error key (lang key suffix) or null when it is fine */
function splash_check(?array $f): ?string {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return 'none';
    if ($f['error'] !== UPLOAD_ERR_OK) return in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'big' : 'file';
    if (!is_uploaded_file($f['tmp_name'])) return 'file';
    if ($f['size'] > SPLASH_MAX_BYTES) return 'big';
    if (!function_exists('imagecreatefrompng')) return 'gd';
    $i = @getimagesize($f['tmp_name']);
    if (!$i || $i[2] !== IMAGETYPE_PNG) return 'type';
    if ($i[0] < 100 || $i[1] < 100 || $i[0] > SPLASH_MAX_SIDE || $i[1] > SPLASH_MAX_SIDE) return 'size';
    return null;
}

/** Saves the picture (re-encoded, so only a clean PNG is ever stored) and works out the page colours. Returns an error key or null */
function splash_save(int $eid, array $f): ?string {
    if ($e = splash_check($f)) return $e;
    $im = @imagecreatefrompng($f['tmp_name']); if (!$im) return 'type';
    imagealphablending($im, false); imagesavealpha($im, true);
    $w = imagesx($im); $h = imagesy($im);
    if ($w > SPLASH_STORE_W) {
        $nw = SPLASH_STORE_W; $nh = max(1, (int)round($h * $nw / $w));
        $n = imagecreatetruecolor($nw, $nh); imagealphablending($n, false); imagesavealpha($n, true); imagefill($n, 0, 0, imagecolorallocatealpha($n, 0, 0, 0, 127));
        imagecopyresampled($n, $im, 0, 0, 0, 0, $nw, $nh, $w, $h); imagedestroy($im); $im = $n;
    }
    $dir = splash_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { imagedestroy($im); return 'file'; }
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "<FilesMatch \"\\.(php|phtml|phar)$\">\nRequire all denied\n</FilesMatch>\n");
    $tmp = $dir . '/.tmp_' . $eid . '_' . bin2hex(random_bytes(4)) . '.png';
    if (!@imagepng($im, $tmp, 6) || !@rename($tmp, splash_file($eid))) { @unlink($tmp); imagedestroy($im); return 'file'; }
    $th = sp_pick(sp_analyse($im)); imagedestroy($im);
    try { sp_store($eid, $th); } catch (Throwable $e) { /* colours are worked out again on the splash page */ }
    return null;
}

/** transparency of the stored picture (0..1), to warn when somebody uploads a picture WITH a background */
function splash_transparency(int $eid): float {
    $im = function_exists('imagecreatefrompng') && splash_has($eid) ? @imagecreatefrompng(splash_file($eid)) : false; if (!$im) return 1.0;
    $a = sp_analyse($im); imagedestroy($im); return (float)$a['transp'];
}

function splash_delete(int $eid): void {
    @unlink(splash_file($eid));
    try { db()->prepare("DELETE FROM event_settings WHERE event_id = ? AND k IN ('splash_bg1','splash_bg2','splash_ink','splash_fx')")->execute([$eid]); } catch (Throwable $e) {}
}
