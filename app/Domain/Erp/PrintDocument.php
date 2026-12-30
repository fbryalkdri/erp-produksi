<?php

namespace App\Domain\Erp;

/**
 * Renders printable business documents (faktur, penawaran, surat jalan) as a dependency-free A4 PDF.
 *
 * Geometry, colours and type are measured from the official Contoh invoice blueprint (INV/2026/00125):
 * Montserrat Regular/Medium/Bold at 10.24pt body and 20.48pt title, a 10%-tint purple arc letterhead,
 * a #ECECEC facts band, a #4A2A92 table header with grey rules, a total pill, payment communication,
 * bulleted terms and a centred footer.
 */
class PrintDocument
{
    private const WIDTH = 595.0;

    private const HEIGHT = 842.0;

    private const LEFT = 26.24;

    private const RIGHT = 568.96;

    private const TEXT_RIGHT = 568.7;

    private const BODY = 10.24;

    private const TITLE = 20.48;

    private const RADIUS = 7.68;

    private const HEADER_HEIGHT = 26.24;

    private const ROW_HEIGHT = 25.6;

    private const LINE_HEIGHT = 12.8;

    private const PAD_LEFT = 5.76;

    private const PAD_RIGHT = 5.5;

    private const CONTENT_BOTTOM = 104.0;

    private const PURPLE = '0.290 0.165 0.573';

    private const INK = '0.067 0.094 0.153';

    private const LABEL = '0.067 0.067 0.067';

    private const MUTED = '0.373 0.388 0.435';

    private const BAND = '0.925 0.925 0.925';

    private const SHADE = '0.953 0.957 0.965';

    private const RULE = '0.604 0.612 0.647';

    private const HEADER_RULE = '0.847 0.855 0.867';

    private const BORDER = '0.216 0.255 0.318';

    private const WHITE = '1 1 1';

    /** Font resource name => file stem in resources/pdf/fonts. */
    private const FONTS = ['F1' => 'Montserrat-Regular', 'F2' => 'Montserrat-Medium', 'F3' => 'Montserrat-Bold'];

    /** @var list<string> */
    private array $pages = [];

    private string $stream = '';

    private float $y = 0;

    private string $title = '';

    /** @var array<string, array{name: string, widths: list<int>, ascent: int, descent: int, capHeight: int, bbox: list<int>, italicAngle: float|int, stemV: int, length: int}> */
    private array $metrics = [];

    /** @var array<string, mixed> */
    private array $settings = [];

    /**
     * @param  array{
     *     title: string,
     *     number: string,
     *     recipient: string,
     *     address?: string|null,
     *     facts: array<string, string|null>,
     *     columns: list<array{label: string, align?: string, shade?: bool}>,
     *     rows: list<list<string>>,
     *     totals?: list<array{0: string, 1: string}>,
     *     payment?: array{reference: string, account: string}|null,
     *     notes?: list<string|null>,
     *     terms?: list<string>,
     *     signatures?: list<string>,
     * }  $document
     */
    public function render(array $document): string
    {
        $this->pages = [];
        $this->settings = (array) config('erp.documents');
        $this->title = trim($document['title'].' '.$document['number']);
        foreach (self::FONTS as $resource => $stem) {
            $this->metrics[$resource] ??= json_decode((string) file_get_contents(resource_path("pdf/fonts/{$stem}.json")), true);
        }

        $this->startPage(true);
        $this->heading($document);
        $this->facts($document['facts']);
        $this->table($document['columns'], $document['rows'], $document['totals'] ?? []);
        $this->closing($document);

        return $this->assemble();
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function heading(array $document): void
    {
        $this->text(self::LEFT, 800.85, (string) ($this->settings['tagline'] ?? ''), self::BODY, 'F3', self::PURPLE);
        if (is_readable($this->markPath())) {
            $this->stream .= "q 19.52 0 0 19.52 543.84 786.61 cm /Mark Do Q\n";
        }
        $this->textRight(self::TEXT_RIGHT, 767.57, (string) ($this->settings['brand_name'] ?? ''), self::BODY);
        $this->textRight(self::TEXT_RIGHT, 752.85, (string) ($this->settings['brand_location'] ?? ''), self::BODY);

        $this->textRight(self::TEXT_RIGHT, 675.6, $this->title, self::TITLE, 'F2', self::PURPLE);

        $y = 683.92;
        $this->text(self::LEFT, $y, $document['recipient'], self::BODY);
        $addressWidth = self::TEXT_RIGHT - $this->width($this->title, self::TITLE, 'F2') - 18 - self::LEFT;
        foreach ($this->wrap((string) ($document['address'] ?? ''), 8.96, max(150, $addressWidth)) as $line) {
            $y -= 12;
            $this->text(self::LEFT, $y, $line, 8.96, 'F1', self::MUTED);
        }
        $this->y = min(655.12, $y - 14);
    }

    /**
     * @param  array<string, string|null>  $facts
     */
    private function facts(array $facts): void
    {
        if ($facts === []) {
            return;
        }
        $top = $this->y;
        $this->roundedRect(self::LEFT, $top - 40.96, self::RIGHT - self::LEFT, 40.96, self::RADIUS, self::BAND);
        $step = (self::RIGHT - self::LEFT - 10.24) / max(4, count($facts));
        $x = self::LEFT + 5.12;
        $last = array_key_last($facts);
        foreach ($facts as $label => $value) {
            $value = trim((string) $value) === '' ? '-' : (string) $value;
            $room = $label === $last ? self::RIGHT - 5.12 - $x : $step - 6;
            $this->text($x, $top - 16, $this->fit((string) $label, self::BODY, $room, 'F3'), self::BODY, 'F3', self::LABEL);
            $this->text($x, $top - 31.36, $this->fit($value, self::BODY, $room), self::BODY);
            $x += $step;
        }
        $this->y = $top - 40.96 - 15.36;
    }

    /**
     * @param  list<array{label: string, align?: string, shade?: bool}>  $columns
     * @param  list<list<string>>  $rows
     * @param  list<array{0: string, 1: string}>  $totals
     */
    private function table(array $columns, array $rows, array $totals): void
    {
        $count = count($columns);
        $rows = array_map(fn (array $row): array => array_map(fn ($cell): string => trim((string) $cell), array_pad(array_slice(array_values($row), 0, $count), $count, '')), $rows);
        $layout = $this->columnLayout($columns, $rows);

        $prepared = [];
        foreach ($rows as $row) {
            $cells = [];
            $lines = 1;
            foreach ($row as $index => $value) {
                $cells[$index] = $layout[$index]['align'] === 'right'
                    ? [$value]
                    : ($this->wrap($value, self::BODY, $layout[$index]['width'] - self::PAD_LEFT - self::PAD_RIGHT) ?: ['']);
                $lines = max($lines, count($cells[$index]));
            }
            $prepared[] = ['cells' => $cells, 'height' => self::ROW_HEIGHT + ($lines - 1) * self::LINE_HEIGHT, 'muted' => false];
        }
        if ($prepared === []) {
            $prepared[] = ['cells' => [0 => ['Tidak ada item.']], 'height' => self::ROW_HEIGHT, 'muted' => true];
        }

        $reserve = count($totals) * 27 + 4;
        while ($prepared !== []) {
            $available = $this->y - self::CONTENT_BOTTOM - self::HEADER_HEIGHT;
            $segment = [];
            $used = 0;
            foreach ($prepared as $position => $row) {
                $needed = $row['height'] + ($position === array_key_last($prepared) ? $reserve : 0);
                if ($segment !== [] && $used + $needed > $available) {
                    break;
                }
                $segment[] = $row;
                $used += $row['height'];
            }
            $prepared = array_slice($prepared, count($segment));
            $this->tableSegment($columns, $layout, $segment, $prepared === [] && $totals !== []);
            if ($prepared !== []) {
                $this->newPage();
            }
        }

        $this->totals($layout, $totals);
    }

    /**
     * @param  list<array{label: string, align?: string, shade?: bool}>  $columns
     * @param  list<list<string>>  $rows
     * @return list<array{x: float, width: float, align: string, shade: bool}>
     */
    private function columnLayout(array $columns, array $rows): array
    {
        $available = self::RIGHT - self::LEFT;
        $padding = self::PAD_LEFT + self::PAD_RIGHT;
        $widths = [];
        $flexible = [];
        foreach ($columns as $index => $column) {
            $cells = array_map(fn (array $row): float => $this->width($row[$index] ?? '', self::BODY), $rows ?: [[]]);
            $natural = max($this->width($column['label'], self::BODY, 'F2'), ...$cells) + $padding;
            if ($index === 0 || ($column['align'] ?? 'left') === 'left') {
                $flexible[$index] = $natural;
            } else {
                $widths[$index] = min(max($natural, 71.68), 150);
            }
        }
        $remaining = $available - array_sum($widths);
        if (count($flexible) === 1) {
            $widths[0] = $remaining;
        } else {
            $widths[0] = max($remaining * 0.5, min($flexible[0], $remaining - 70 * (count($flexible) - 1)));
            $rest = $remaining - $widths[0];
            $others = array_slice($flexible, 1, null, true);
            $total = array_sum($others) ?: 1;
            foreach ($others as $index => $natural) {
                $widths[$index] = $rest * $natural / $total;
            }
        }

        $layout = [];
        $x = self::LEFT;
        foreach ($columns as $index => $column) {
            $layout[$index] = ['x' => $x, 'width' => $widths[$index], 'align' => $column['align'] ?? 'left', 'shade' => (bool) ($column['shade'] ?? false)];
            $x += $widths[$index];
        }

        return $layout;
    }

    /**
     * @param  list<array{label: string}>  $columns
     * @param  list<array{x: float, width: float, align: string, shade: bool}>  $layout
     * @param  list<array{cells: array<int, list<string>>, height: float, muted: bool}>  $segment
     */
    private function tableSegment(array $columns, array $layout, array $segment, bool $joinsTotals): void
    {
        $width = self::RIGHT - self::LEFT;
        $top = $this->y;
        $bodyTop = $top - self::HEADER_HEIGHT;
        $bottom = $bodyTop - array_sum(array_column($segment, 'height'));
        $r = self::RADIUS;
        $outline = $this->cornerPath(self::LEFT, $bottom, $width, $top - $bottom, [$r, $r, $joinsTotals ? 0 : $r, $r]);

        $this->stream .= "q {$outline} W n\n";
        foreach ($layout as $column) {
            if ($column['shade']) {
                $this->rect($column['x'], $bottom, $column['width'], $bodyTop - $bottom, self::SHADE);
            }
        }
        $this->rect(self::LEFT, $bodyTop, $width, self::HEADER_HEIGHT, self::PURPLE);
        $this->stream .= "Q\n";
        $this->line(self::LEFT, $bodyTop + 0.32, self::RIGHT, $bodyTop + 0.32, self::HEADER_RULE);

        foreach ($columns as $index => $column) {
            $this->cellText($layout[$index], $top - 16.64, $column['label'], 'F2', self::WHITE);
        }

        $rowTop = $bodyTop;
        foreach ($segment as $position => $row) {
            foreach ($row['cells'] as $index => $lines) {
                foreach ($lines as $line => $text) {
                    $this->cellText($layout[$index], $rowTop - 16 - $line * self::LINE_HEIGHT, $text, 'F1', $row['muted'] ? self::MUTED : self::INK);
                }
            }
            $rowTop -= $row['height'];
            if ($position < count($segment) - 1) {
                $this->line(self::LEFT, $rowTop + 0.32, self::RIGHT, $rowTop + 0.32, self::RULE);
            }
        }
        foreach (array_slice($layout, 1) as $column) {
            $this->line($column['x'] - 0.32, $bottom, $column['x'] - 0.32, $bodyTop, self::RULE);
        }
        $this->stream .= sprintf("%s RG 0.64 w %s S\n", self::BORDER, $outline);
        $this->y = $bottom;
    }

    /**
     * @param  list<array{x: float, width: float, align: string, shade: bool}>  $layout
     * @param  list<array{0: string, 1: string}>  $totals
     */
    private function totals(array $layout, array $totals): void
    {
        $amountColumn = end($layout);
        foreach ($totals as $position => [$label, $value]) {
            $primary = $position === 0;
            $amountWidth = max($amountColumn['width'], $this->width($value, self::BODY, 'F3') + self::PAD_LEFT + self::PAD_RIGHT);
            $labelWidth = $this->width($label, self::BODY, 'F3') + self::PAD_LEFT + self::PAD_RIGHT;
            $x = self::RIGHT - $amountWidth - $labelWidth;
            $top = $this->y - ($primary ? 0 : 4);
            $r = self::RADIUS;
            $path = $this->cornerPath($x, $top - self::HEADER_HEIGHT, $amountWidth + $labelWidth, self::HEADER_HEIGHT, $primary ? [0, 0, $r, $r] : [$r, $r, $r, $r]);
            $this->stream .= ($primary ? self::PURPLE : self::BAND)." rg {$path} f\n";
            if ($primary) {
                $this->stream .= sprintf("%s RG 0.64 w %s S\n", self::BORDER, $path);
            }
            $color = $primary ? self::WHITE : self::INK;
            $this->text($x + self::PAD_LEFT, $top - 16, $label, self::BODY, 'F3', $color);
            $this->textRight(self::RIGHT - self::PAD_RIGHT, $top - 16, $value, self::BODY, 'F3', $color);
            $this->y = $top - self::HEADER_HEIGHT;
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function closing(array $document): void
    {
        $this->y -= 20.48;
        if ($payment = $document['payment'] ?? null) {
            $this->ensureSpace(32);
            $this->labelledLine('Komunikasi Pembayaran: ', $payment['reference']);
            $this->y -= 15.36;
            $this->labelledLine('pada akun ini: ', $payment['account']);
            $this->y -= 25.6;
        }

        $notes = array_values(array_filter(array_map(fn ($note): string => trim((string) $note), $document['notes'] ?? [])));
        foreach ($notes as $note) {
            foreach ($this->wrap($note, self::BODY, self::RIGHT - self::LEFT) as $line) {
                $this->ensureSpace(16);
                $this->text(self::LEFT, $this->y, $line, self::BODY);
                $this->y -= 15.36;
            }
            $this->y -= 10.24;
        }

        foreach ($document['terms'] ?? [] as $term) {
            $lines = $this->wrap($term, self::BODY, self::RIGHT - 46.72);
            $this->ensureSpace(count($lines) * 15.36);
            $this->circle(39.36, $this->y + 3.3, 1.6, self::MUTED);
            foreach ($lines as $line) {
                $this->text(46.72, $this->y, $line, self::BODY, 'F1', self::MUTED);
                $this->y -= 15.36;
            }
        }

        $signatures = $document['signatures'] ?? [];
        if ($signatures !== []) {
            $this->ensureSpace(100);
            $this->y -= 16;
            $boxWidth = 160;
            $x = self::RIGHT - count($signatures) * ($boxWidth + 24) + 24;
            foreach ($signatures as $signature) {
                $this->text($x, $this->y, $signature, self::BODY, 'F3', self::LABEL);
                $this->line($x, $this->y - 60, $x + $boxWidth, $this->y - 60, self::BORDER);
                $this->text($x, $this->y - 74, 'Nama & tanggal', 8.96, 'F1', self::MUTED);
                $x += $boxWidth + 24;
            }
            $this->y -= 84;
        }
    }

    private function labelledLine(string $label, string $value): void
    {
        $this->text(self::LEFT, $this->y, $label, self::BODY);
        $this->text(self::LEFT + $this->width($label, self::BODY), $this->y, $value, self::BODY, 'F3');
    }

    /**
     * @param  array{x: float, width: float, align: string}  $column
     */
    private function cellText(array $column, float $baseline, string $text, string $font, string $color): void
    {
        $column['align'] === 'right'
            ? $this->textRight($column['x'] + $column['width'] - self::PAD_RIGHT, $baseline, $text, self::BODY, $font, $color)
            : $this->text($column['x'] + self::PAD_LEFT, $baseline, $text, self::BODY, $font, $color);
    }

    private function ensureSpace(float $height): void
    {
        if ($this->y - $height < self::CONTENT_BOTTOM) {
            $this->newPage();
        }
    }

    /** Draws the blueprint's 10% purple arc (top right) and 10% ink wave (bottom left). */
    private function startPage(bool $first): void
    {
        $this->stream = "/Tint gs\n".self::PURPLE.' rg '.$this->circlePath(531.2, 1047.25, 352)." f\n"
            ."0.067 0.067 0.067 rg 320 -55.92 m 0 -55.92 l 0 85.82 l 16.85 88.57 34.15 90 51.78 90 c 164.18 90 263.02 31.91 320 -55.92 c h f\n"
            ."/Opaque gs\n";
        $this->y = $first ? self::HEIGHT : 672;
    }

    private function newPage(): void
    {
        $this->pages[] = $this->stream;
        $this->startPage(false);
    }

    private function fit(string $text, float $size, float $maxWidth, string $font = 'F1'): string
    {
        if ($this->width($text, $size, $font) <= $maxWidth) {
            return $text;
        }
        while (mb_strlen($text) > 1 && $this->width($text.'...', $size, $font) > $maxWidth) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'...';
    }

    /**
     * Rectangle path with its own radius per corner.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $radii  top-left, top-right, bottom-right, bottom-left
     */
    private function cornerPath(float $x, float $y, float $width, float $height, array $radii): string
    {
        [$topLeft, $topRight, $bottomRight, $bottomLeft] = $radii;
        $k = 0.5523;
        $right = $x + $width;
        $top = $y + $height;

        return sprintf('%.2F %.2F m ', $x + $bottomLeft, $y)
            .sprintf('%.2F %.2F l ', $right - $bottomRight, $y)
            .($bottomRight > 0 ? sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $right - $bottomRight * (1 - $k), $y, $right, $y + $bottomRight * (1 - $k), $right, $y + $bottomRight) : '')
            .sprintf('%.2F %.2F l ', $right, $top - $topRight)
            .($topRight > 0 ? sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $right, $top - $topRight * (1 - $k), $right - $topRight * (1 - $k), $top, $right - $topRight, $top) : '')
            .sprintf('%.2F %.2F l ', $x + $topLeft, $top)
            .($topLeft > 0 ? sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x + $topLeft * (1 - $k), $top, $x, $top - $topLeft * (1 - $k), $x, $top - $topLeft) : '')
            .sprintf('%.2F %.2F l ', $x, $y + $bottomLeft)
            .($bottomLeft > 0 ? sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x, $y + $bottomLeft * (1 - $k), $x + $bottomLeft * (1 - $k), $y, $x + $bottomLeft, $y) : '')
            .'h';
    }

    private function roundedRect(float $x, float $y, float $width, float $height, float $radius, string $fill): void
    {
        $this->stream .= $fill.' rg '.$this->cornerPath($x, $y, $width, $height, [$radius, $radius, $radius, $radius])." f\n";
    }

    private function rect(float $x, float $y, float $width, float $height, string $fill): void
    {
        $this->stream .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $fill, $x, $y, $width, $height);
    }

    private function circlePath(float $cx, float $cy, float $r): string
    {
        $k = $r * 0.5523;

        return sprintf(
            '%.2F %.2F m %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c h',
            $cx + $r, $cy,
            $cx + $r, $cy + $k, $cx + $k, $cy + $r, $cx, $cy + $r,
            $cx - $k, $cy + $r, $cx - $r, $cy + $k, $cx - $r, $cy,
            $cx - $r, $cy - $k, $cx - $k, $cy - $r, $cx, $cy - $r,
            $cx + $k, $cy - $r, $cx + $r, $cy - $k, $cx + $r, $cy,
        );
    }

    private function circle(float $cx, float $cy, float $r, string $fill): void
    {
        $this->stream .= $fill.' rg '.$this->circlePath($cx, $cy, $r)." f\n";
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $color, float $weight = 0.64): void
    {
        $this->stream .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $color, $weight, $x1, $y1, $x2, $y2);
    }

    private function text(float $x, float $y, string $text, float $size, string $font = 'F1', string $color = self::INK): void
    {
        if ($text === '') {
            return;
        }
        $this->stream .= sprintf("%s rg BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $color, $font, $size, $x, $y, $this->pdfString($text));
    }

    private function textRight(float $right, float $y, string $text, float $size, string $font = 'F1', string $color = self::INK): void
    {
        $this->text($right - $this->width($text, $size, $font), $y, $text, $size, $font, $color);
    }

    private function textCenter(float $y, string $text, float $size, string $color): void
    {
        $this->text((self::WIDTH - $this->width($text, $size)) / 2, $y, $text, $size, 'F1', $color);
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, float $size, float $maxWidth, string $font = 'F1'): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($this->width($candidate, $size, $font) <= $maxWidth) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                while ($this->width($word, $size, $font) > $maxWidth && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word) - 1;
                    while ($cut > 1 && $this->width(mb_substr($word, 0, $cut), $size, $font) > $maxWidth) {
                        $cut--;
                    }
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function width(string $text, float $size, string $font = 'F1'): float
    {
        $widths = $this->metrics[$font]['widths'];
        $total = 0;
        foreach (str_split($this->encode($text)) as $byte) {
            $code = ord($byte);
            $total += $code >= 32 ? ($widths[$code - 32] ?: 600) : 0;
        }

        return $total * $size / 1000;
    }

    private function encode(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);

        return $encoded === false ? (string) preg_replace('/[^\x20-\x7E]/', '?', $text) : $encoded;
    }

    private function pdfString(string $text): string
    {
        return strtr($this->encode($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ', "\t" => ' ']);
    }

    private function markPath(): string
    {
        return resource_path('pdf/document-mark-mask.zlib');
    }

    private function assemble(): string
    {
        $this->pages[] = $this->stream;
        $count = count($this->pages);
        $email = (string) ($this->settings['email'] ?? '');

        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
        $fontRefs = [];
        foreach (self::FONTS as $resource => $stem) {
            $metric = $this->metrics[$resource];
            $file = (string) file_get_contents(resource_path("pdf/fonts/{$stem}.ttf.z"));
            $objects[] = '<< /Length '.strlen($file).' /Length1 '.$metric['length']." /Filter /FlateDecode >>\nstream\n".$file."\nendstream";
            $fileId = count($objects);
            $objects[] = sprintf('<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%s] /ItalicAngle %s /Ascent %d /Descent %d /CapHeight %d /StemV %d /FontFile2 %d 0 R >>',
                $metric['name'], implode(' ', $metric['bbox']), $metric['italicAngle'], $metric['ascent'], $metric['descent'], $metric['capHeight'], $metric['stemV'], $fileId);
            $descriptorId = count($objects);
            $objects[] = sprintf('<< /Type /Font /Subtype /TrueType /BaseFont /%s /FirstChar 32 /LastChar 255 /Widths [%s] /Encoding /WinAnsiEncoding /FontDescriptor %d 0 R >>',
                $metric['name'], implode(' ', $metric['widths']), $descriptorId);
            $fontRefs[] = '/'.$resource.' '.count($objects).' 0 R';
        }

        $xObjects = '';
        if (is_readable($this->markPath())) {
            $mask = (string) file_get_contents($this->markPath());
            $objects[] = '<< /Type /XObject /Subtype /Image /Width 200 /Height 200 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length '
                .strlen($mask)." >>\nstream\n".$mask."\nendstream";
            $maskId = count($objects);
            $ink = (string) gzcompress(str_repeat("\x11\x11\x11", 200 * 200), 9);
            $objects[] = '<< /Type /XObject /Subtype /Image /Width 200 /Height 200 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /SMask '
                .$maskId.' 0 R /Length '.strlen($ink)." >>\nstream\n".$ink."\nendstream";
            $xObjects = ' /XObject << /Mark '.count($objects).' 0 R >>';
        }
        $objects[] = '<< /Tint << /Type /ExtGState /ca 0.101961 >> /Opaque << /Type /ExtGState /ca 1 >> >>';
        $resources = '/Font << '.implode(' ', $fontRefs).' >> /ExtGState '.count($objects).' 0 R'.$xObjects;

        $references = [];
        foreach ($this->pages as $index => $content) {
            $this->stream = '';
            $this->textCenter(63.76, $email, self::BODY, self::INK);
            $this->textCenter(45.84, 'Halaman '.($index + 1).' / '.$count, self::BODY, self::MUTED);
            $content .= $this->stream;

            $pageId = count($objects) + 1;
            $references[] = $pageId.' 0 R';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << '.$resources.' >> /Contents '.($pageId + 1).' 0 R >>';
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }
        $objects[1] = '<< /Type /Pages /Count '.$count.' /Kids ['.implode(' ', $references).'] >>';
        $objects[] = '<< /Title ('.$this->pdfString($this->title).') /Producer (CONTOH PRODUKSI ERP) >>';
        $infoId = count($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 ".$size."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= str_pad((string) $offset, 10, '0', STR_PAD_LEFT)." 00000 n \n";
        }

        return $pdf.'trailer'."\n<< /Size ".$size.' /Root 1 0 R /Info '.$infoId." 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
