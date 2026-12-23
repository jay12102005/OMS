<?php
/** A tiny PDF writer (A4, Helvetica, tables). Only Latin text: other scripts become '?' (the Excel backup holds everything in full). */
class SimplePdf {
    private array $pages = []; private string $cur = ''; private float $y = 0; private const W = 595.0, H = 842.0, M = 40.0;
    private static array $w = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
    public function __construct(private string $title, private string $footer = '') { $this->newPage(); }
    public static function clean(string $s): string {
        $s = str_replace(['₹', '−', '–', '—', '‘', '’', '“', '”', '•', '…', "\t"], ['Rs.', '-', '-', '-', "'", "'", '"', '"', '*', '...', ' '], $s);
        $s = preg_replace('/[^\x20-\x7E\xA0-\xFF]+/u', '?', preg_replace('/[\x00-\x1F]/', ' ', $s));
        $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s); return $s === false ? '?' : $s;
    }
    public function width(string $s, float $size): float { $t = 0; foreach (str_split($s) as $c) { $o = ord($c); $t += ($o >= 32 && $o <= 126) ? self::$w[$o - 32] : 556; } return $t * $size / 1000; }
    private function esc(string $s): string { return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s); }
    private function fit(string $s, float $size, float $max): string {
        $s = self::clean($s); if ($this->width($s, $size) <= $max) return $s;
        while ($s !== '' && $this->width($s . '...', $size) > $max) $s = substr($s, 0, -1); return $s . '...';
    }
    private function newPage(): void {
        if ($this->cur !== '') $this->pages[] = $this->cur;
        $this->cur = ''; $this->y = self::H - self::M;
        $this->put(self::M, $this->y, $this->title, 8, false, '0.4 0.4 0.4 rg'); $this->y -= 22;
    }
    private function put(float $x, float $y, string $text, float $size, bool $bold, string $color = '0 0 0 rg'): void {
        $this->cur .= sprintf("BT /%s %.1f Tf %s %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $color, $x, $y, $this->esc($text));
    }
    private function need(float $h): void { if ($this->y - $h < self::M + 16) $this->newPage(); }
    public function heading(string $s, float $size = 14): void { $this->need($size + 14); $this->y -= 4; $this->put(self::M, $this->y - $size, $this->fit($s, $size, self::W - 2 * self::M), $size, true); $this->y -= $size + 8; }
    public function line(string $s, float $size = 9): void { $this->need($size + 5); $this->put(self::M, $this->y - $size, $this->fit($s, $size, self::W - 2 * self::M), $size, false); $this->y -= $size + 5; }
    public function gap(float $h = 8): void { $this->y -= $h; }
    /** One free-positioned row: $cells = [[x, text, 'L'|'R', bold], ...]; x = left edge ('L') or right edge ('R') from the left margin; $shade = grey band */
    public function cells(array $cells, bool $shade = false, float $size = 8.5): void {
        $rh = 13; $this->need($rh);
        if ($shade) $this->cur .= sprintf("0.93 0.95 0.94 rg %.2f %.2f %.2f %.2f re f\n", self::M, $this->y - $rh + 2, self::W - 2 * self::M, $rh);
        foreach ($cells as $c) {
            [$x, $text, $al] = $c; $bold = !empty($c[3]); if ((string)$text === '') continue;
            $max = $al === 'R' ? max(40.0, $x - 6) : self::W - 2 * self::M - $x - 6; $t = $this->fit((string)$text, $size, $max);
            $px = $al === 'R' ? self::M + $x - 3 - $this->width($t, $size) : self::M + $x + 3;
            $this->put($px, $this->y - $rh + 5, $t, $size, $bold);
        }
        $this->y -= $rh;
    }
    /** $widths: relative column widths; $align: 'L'|'R' per column; $total: bold last row */
    public function table(array $head, array $rows, array $widths, array $align, bool $totalRow = false): void {
        $size = 8.5; $rh = 13; $avail = self::W - 2 * self::M; $sum = array_sum($widths); $cw = array_map(fn($w) => $w / $sum * $avail, $widths);
        $draw = function (array $cells, bool $bold, bool $shade) use ($size, $rh, $cw, $align) {
            if ($shade) $this->cur .= sprintf("0.93 0.95 0.94 rg %.2f %.2f %.2f %.2f re f\n", self::M, $this->y - $rh + 2, self::W - 2 * self::M, $rh);
            $x = self::M;
            foreach ($cells as $i => $c) {
                $room = $cw[$i]; if (($align[$i] ?? 'L') === 'L') for ($j = $i + 1; $j < count($cells) && trim((string)$cells[$j]) === ''; $j++) $room += $cw[$j];   // a long text may run over the empty cells next to it
                $t = $this->fit((string)$c, $size, $room - 6);
                $px = ($align[$i] ?? 'L') === 'R' ? $x + $cw[$i] - 3 - $this->width($t, $size) : $x + 3;
                $this->put($px, $this->y - $rh + 5, $t, $size, $bold); $x += $cw[$i];
            }
            $this->y -= $rh;
        };
        $this->need($rh * 3); $draw($head, true, true);
        $n = count($rows);
        foreach ($rows as $k => $r) {
            if ($this->y - $rh < self::M + 16) { $this->newPage(); $draw($head, true, true); }
            $draw($r['c'] ?? $r, !empty($r['b']) || ($totalRow && $k === $n - 1), false);
        }
        $this->y -= 6;
    }
    public function output(): string {
        $this->pages[] = $this->cur; $this->cur = '';
        $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', 4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = []; $np = count($this->pages); $id = 5;
        foreach ($this->pages as $i => $c) {
            $c .= sprintf("BT /F1 8 Tf 0.4 0.4 0.4 rg %.2f 24 Td (%s) Tj ET\n", self::M, $this->esc(self::clean($this->footer . '   Page ' . ($i + 1) . ' / ' . $np)));
            $z = gzcompress($c);
            $objs[$id] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents " . ($id + 1) . " 0 R >>";
            $objs[$id + 1] = "<< /Length " . strlen($z) . " /Filter /FlateDecode >>\nstream\n" . $z . "\nendstream";
            $kids[] = "$id 0 R"; $id += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $np . ' >>';
        ksort($objs); $out = "%PDF-1.4\n"; $off = [];
        foreach ($objs as $n => $o) { $off[$n] = strlen($out); $out .= "$n 0 obj\n$o\nendobj\n"; }
        $x = strlen($out); $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($objs as $n => $o) $out .= sprintf("%010d 00000 n \n", $off[$n]);
        return $out . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
    }
}
