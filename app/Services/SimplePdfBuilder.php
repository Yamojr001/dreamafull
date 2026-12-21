<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Lightweight, zero-dependency PDF 1.4 generator for clinical patient and doctor summaries.
 * Produces valid multi-page A4 PDF documents with watermarks, headings, sections, and footers.
 */
final class SimplePdfBuilder
{
    /** @var list<array{type: string, text: string}> */
    private array $items = [];

    public function __construct(
        private readonly string $title,
        private readonly string $subtitle = '',
        private readonly string $watermark = '',
        private readonly string $footer = 'Patient-reported screening data. Not a diagnosis.',
    ) {}

    public function addHeading(string $text): self
    {
        $this->items[] = ['type' => 'heading', 'text' => $text];

        return $this;
    }

    public function addLine(string $text): self
    {
        foreach (explode("\n", wordwrap($text, 88, "\n", true)) as $chunk) {
            $this->items[] = ['type' => 'line', 'text' => $chunk];
        }

        return $this;
    }

    public function addSpacer(): self
    {
        $this->items[] = ['type' => 'spacer', 'text' => ''];

        return $this;
    }

    public function render(): string
    {
        $pages = $this->paginateStreams();
        $objects = [];

        // Object 1: Catalog, Object 2: Pages, Object 3: Font Regular, Object 4: Font Bold
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

        $pageObjIds = [];
        $nextId = 5;
        foreach ($pages as $stream) {
            $contentId = $nextId++;
            $pageId = $nextId++;
            $len = strlen($stream);
            $objects[$contentId] = "<< /Length {$len} >>\nstream\n{$stream}\nendstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentId} 0 R >>";
            $pageObjIds[] = $pageId;
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageObjIds));
        $count = count($pageObjIds);
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count {$count} >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $total = count($objects) + 1;
        $pdf .= "xref\n0 {$total}\n0000000000 65535 f \n";
        foreach ($objects as $id => $_body) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= "trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /** @return list<string> */
    private function paginateStreams(): array
    {
        $pages = [];
        $pageNum = 1;
        $commands = [];
        $y = 795;

        $startPage = function () use (&$commands, &$y, &$pageNum): void {
            $commands = [];
            $y = 795;
            if ($this->watermark !== '') {
                $commands[] = '0.55 0.58 0.65 rg';
                $commands[] = $this->textCmd('F1', 8, 48, 818, $this->watermark);
                $commands[] = '0.07 0.14 0.23 rg';
            }
            if ($pageNum === 1) {
                $commands[] = '0.07 0.14 0.23 rg';
                $commands[] = $this->textCmd('F2', 16, 48, $y, $this->title);
                $y -= 18;
                if ($this->subtitle !== '') {
                    $commands[] = '0.36 0.40 0.47 rg';
                    $commands[] = $this->textCmd('F1', 10, 48, $y, $this->subtitle);
                    $y -= 16;
                }
                $commands[] = '0.85 0.87 0.90 RG 0.8 w 48 ' . $y . ' m 547 ' . $y . ' l S';
                $y -= 18;
            }
        };

        $finishPage = function () use (&$pages, &$commands, &$pageNum): void {
            $commands[] = '0.85 0.87 0.90 RG 0.5 w 48 52 m 547 52 l S';
            $commands[] = '0.36 0.40 0.47 rg';
            $commands[] = $this->textCmd('F1', 8.5, 48, 38, $this->footer . "  |  Page {$pageNum}");
            $pages[] = implode("\n", $commands);
            $pageNum++;
        };

        $startPage();
        foreach ($this->items as $item) {
            $step = match ($item['type']) {
                'heading' => 22,
                'spacer' => 10,
                default => 14,
            };

            if ($y - $step < 68) {
                $finishPage();
                $startPage();
            }

            if ($item['type'] === 'heading') {
                $y -= 6;
                $commands[] = '0.23 0.25 0.75 rg';
                $commands[] = $this->textCmd('F2', 11.5, 48, $y, $item['text']);
                $y -= 16;
            } elseif ($item['type'] === 'spacer') {
                $y -= 10;
            } else {
                $commands[] = '0.07 0.14 0.23 rg';
                $commands[] = $this->textCmd('F1', 9.5, 48, $y, $item['text']);
                $y -= 14;
            }
        }
        $finishPage();

        return $pages;
    }

    private function textCmd(string $font, float $size, float $x, float $y, string $text): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);

        return sprintf('BT /%s %.1f Tf %.1f %.1f Td (%s) Tj ET', $font, $size, $x, $y, $escaped);
    }
}
