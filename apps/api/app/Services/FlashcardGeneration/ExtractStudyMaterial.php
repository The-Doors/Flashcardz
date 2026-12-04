<?php

namespace App\Services\FlashcardGeneration;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Smalot\PdfParser\Parser;
use Throwable;
use ZipArchive;

class ExtractStudyMaterial
{
    /** Longest material, in characters, that is sent to the model. */
    public const MAX_CHARACTERS = 48000;

    /** Largest uncompressed slide XML accepted from a .pptx archive, to guard against zip bombs. */
    private const MAX_PPTX_XML_BYTES = 30 * 1024 * 1024;

    /** Theme color names that the default color map points slide text at. */
    private const SCHEME_COLOR_ALIASES = ['tx1' => 'dk1', 'tx2' => 'dk2', 'bg1' => 'lt1', 'bg2' => 'lt2'];

    public function __construct(private FindRedText $redText) {}

    public function fromFile(UploadedFile $file): string
    {
        $path = $file->getRealPath();

        if ($path === false) {
            throw new FlashcardGenerationException('unreadable_document');
        }

        return $this->normalize(match (strtolower($file->getClientOriginalExtension())) {
            'pdf' => $this->pdfText($path),
            'pptx' => $this->pptxText($path),
            'txt', 'md' => $this->plainText($path),
            default => throw new FlashcardGenerationException('unreadable_document'),
        });
    }

    public function fromNotes(string $notes): string
    {
        return $this->normalize($notes);
    }

    private function normalize(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $text = preg_replace('/[^\P{C}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text)) ?? '';
        $text = trim(preg_replace(['/[ \t]+/', '/\n{3,}/'], [' ', "\n\n"], $text) ?? '');

        if ($text === '') {
            throw new FlashcardGenerationException('no_text_found');
        }

        if (mb_strlen($text) > self::MAX_CHARACTERS) {
            throw new FlashcardGenerationException('material_too_long');
        }

        return $text;
    }

    private function plainText(string $path): string
    {
        $text = file_get_contents($path);

        if ($text === false) {
            throw new FlashcardGenerationException('unreadable_document');
        }

        return $text;
    }

    private function pdfText(string $path): string
    {
        try {
            $pages = (new Parser)->parseFile($path)->getPages();
            $sections = [];

            foreach (array_values($pages) as $index => $page) {
                $text = trim($page->getText());
                $red = $this->redText->inPdfPage($page);

                if ($text !== '' || $red !== []) {
                    $sections[] = $this->section('Page '.($index + 1), $text, '', $red);
                }
            }

            return implode("\n\n", $sections);
        } catch (Throwable) {
            throw new FlashcardGenerationException('unreadable_document');
        }
    }

    /**
     * Formats one slide or page. Red text is listed separately so the model can prioritize it.
     *
     * @param  list<string>  $red
     */
    private function section(string $label, string $text, string $notes, array $red): string
    {
        return "{$label}:\n{$text}"
            .($notes === '' ? '' : "\nSpeaker notes:\n{$notes}")
            .($red === [] ? '' : "\nRed text:\n- ".implode("\n- ", $red));
    }

    private function pptxText(string $path): string
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new FlashcardGenerationException('unreadable_document');
        }

        try {
            $slides = [];

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (preg_match('~^ppt/slides/slide([0-9]+)\.xml$~D', $name, $matches)) {
                    $slides[(int) $matches[1]] = $name;
                }
            }

            if ($slides === []) {
                throw new FlashcardGenerationException('unreadable_document');
            }

            ksort($slides);
            $budget = self::MAX_PPTX_XML_BYTES;
            $theme = $this->themeColors($zip, $budget);
            $sections = [];

            foreach ($slides as $number => $slide) {
                $content = $this->slideXmlText($this->zipEntry($zip, $slide, $budget), $theme);
                $notesPath = $this->notesPath($zip, $slide, $budget);
                $notes = $notesPath === null ? ['text' => '', 'red' => []]
                    : $this->slideXmlText($this->zipEntry($zip, $notesPath, $budget), $theme, true);
                $sections[] = $this->section("Slide {$number}", $content['text'], $notes['text'],
                    $this->redText->clean([...$content['red'], ...$notes['red']]));
            }

            return implode("\n\n", $sections);
        } finally {
            $zip->close();
        }
    }

    private function zipEntry(ZipArchive $zip, string $name, int &$budget): string
    {
        $size = $zip->statName($name)['size'] ?? null;

        if (! is_int($size) || $size > $budget) {
            throw new FlashcardGenerationException('unreadable_document');
        }

        $budget -= $size;
        $contents = $zip->getFromName($name);

        if ($contents === false) {
            throw new FlashcardGenerationException('unreadable_document');
        }

        return $contents;
    }

    /** Finds the speaker notes part linked from a slide's relationships file. */
    private function notesPath(ZipArchive $zip, string $slide, int &$budget): ?string
    {
        $rels = 'ppt/slides/_rels/'.basename($slide).'.rels';

        if ($zip->locateName($rels) === false) {
            return null;
        }

        $xpath = $this->xpath($this->zipEntry($zip, $rels, $budget));
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/package/2006/relationships');

        foreach ($xpath->query('//r:Relationship') ?: [] as $relationship) {
            if (str_ends_with((string) $relationship->getAttribute('Type'), '/notesSlide')
                && preg_match('~^\.\./notesSlides/(notesSlide[0-9]+\.xml)$~D', (string) $relationship->getAttribute('Target'), $matches)) {
                return 'ppt/notesSlides/'.$matches[1];
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $theme
     * @return array{text: string, red: list<string>}
     */
    private function slideXmlText(string $xml, array $theme, bool $isNotes = false): array
    {
        $xpath = $this->drawingXpath($xml);
        $shapes = $isNotes ? '//p:sp[.//p:ph[@type="body"]]' : '//p:sp | //p:graphicFrame';
        $paragraphs = [];
        $red = [];

        foreach ($xpath->query($shapes) ?: [] as $shape) {
            foreach ($xpath->query('.//a:p', $shape) ?: [] as $paragraph) {
                $line = '';
                $phrase = '';

                foreach ($xpath->query('.//a:t', $paragraph) ?: [] as $run) {
                    $line .= $run->textContent;

                    if ($run->parentNode instanceof DOMElement && $this->isRedRun($xpath, $run->parentNode, $theme)) {
                        $phrase .= $run->textContent;
                    } else {
                        $red[] = $phrase;
                        $phrase = '';
                    }
                }

                $red[] = $phrase;

                if (trim($line) !== '') {
                    $paragraphs[] = trim($line);
                }
            }
        }

        return ['text' => implode("\n", $paragraphs), 'red' => $this->redText->clean($red)];
    }

    /**
     * Checks a run's explicit text fill or highlight color.
     *
     * @param  array<string, string>  $theme
     */
    private function isRedRun(DOMXPath $xpath, DOMElement $run, array $theme): bool
    {
        foreach ($xpath->query('a:rPr/a:solidFill/* | a:rPr/a:highlight/*', $run) ?: [] as $color) {
            $value = $color->getAttribute('val');
            $hex = match ($color->localName) {
                'srgbClr' => $value,
                'sysClr' => $color->getAttribute('lastClr'),
                'schemeClr' => $theme[self::SCHEME_COLOR_ALIASES[$value] ?? $value] ?? null,
                'prstClr' => in_array($value, ['red', 'darkRed'], true) ? 'FF0000' : null,
                default => null,
            };

            if ($this->redText->isRedHex($hex)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> theme color names (dk1, accent1, …) mapped to RGB hex */
    private function themeColors(ZipArchive $zip, int &$budget): array
    {
        if ($zip->locateName('ppt/theme/theme1.xml') === false) {
            return [];
        }

        $xpath = $this->drawingXpath($this->zipEntry($zip, 'ppt/theme/theme1.xml', $budget));
        $colors = [];

        foreach ($xpath->query('//a:clrScheme/*') ?: [] as $entry) {
            $color = $xpath->query('a:srgbClr/@val | a:sysClr/@lastClr', $entry)?->item(0);

            if ($color !== null) {
                $colors[$entry->localName] = $color->nodeValue;
            }
        }

        return $colors;
    }

    private function drawingXpath(string $xml): DOMXPath
    {
        $xpath = $this->xpath($xml);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');

        return $xpath;
    }

    private function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument;

        if (str_contains($xml, '<!DOCTYPE') || ! @$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new FlashcardGenerationException('unreadable_document');
        }

        return new DOMXPath($document);
    }
}
