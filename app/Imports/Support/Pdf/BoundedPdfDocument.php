<?php

namespace App\Imports\Support\Pdf;

use App\Imports\Exceptions\PdfLimitException;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementMissing;
use Smalot\PdfParser\Element\ElementNull;
use Smalot\PdfParser\Element\ElementXRef;
use Smalot\PdfParser\Exception\MissingCatalogException;
use Smalot\PdfParser\Font;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Pages;
use Smalot\PdfParser\PDFObject;
use SplObjectStorage;

/**
 * PDF Document with strictly bounded ToUnicode CMap validation, page-tree
 * traversal, Form XObject graph bounds, and page /Contents aliasing guards.
 *
 * Stock Smalot\PdfParser:
 *  - iterates unbounded ToUnicode beginbfrange loops and arbitrary destination
 *    string lengths in Font::loadTranslateTable() during Document::init();
 *  - expands acyclic Pages DAGs exponentially in Pages::getPages(true);
 *  - fails to detect Form XObject cycles because Form::getText() pushes a fresh
 *    temporary PDFObject onto PDFObject::$recursionStack;
 *  - concatenates aliased /Contents stream references without deduplication or
 *    byte limits in Page::extractRawData() and Page::getTextArray().
 */
final class BoundedPdfDocument extends Document
{
    private const MAX_CMAP_BYTES_PER_FONT = 256 * 1024;

    private const MAX_TOTAL_CMAP_BYTES = 2 * 1024 * 1024;

    private const MAX_TOTAL_CMAP_ENTRIES = 65_536;

    /** At most 16 UTF-16 code units (64 hex chars) per single CMap mapping. */
    private const MAX_CMAP_DEST_HEX_CHARS = 64;

    private const MAX_CONTENT_PAREN_DEPTH = 64;

    private const MAX_ESCAPED_PARENS_PER_STRING = 128;

    private const MAX_ESCAPED_PARENS_PER_STREAM = 2_048;

    private const MAX_MARKED_CONTENT_DICTS = 1_024;

    private const MAX_INLINE_IMAGES_PER_STREAM = 128;

    private const MAX_DO_OPERATORS_PER_STREAM = 64;

    private const MAX_TJ_ARRAY_BYTES = 32 * 1024;

    private const MAX_XOBJECT_DEPTH = 8;

    private const MAX_XOBJECT_VISITS = 256;

    private const MAX_FONTS_PER_PAGE = 256;

    /** @var array<int, Page>|null */
    private ?array $resolvedPages = null;

    public function __construct(
        private readonly int $maxPages,
        private readonly int $maxPageTreeVisits,
        private readonly int $maxCmapEntries,
        private readonly int $maxPageContentsEntries,
        private readonly int $maxPageContentBytes,
        private readonly int $maxTotalContentBytes,
    ) {
        parent::__construct();
    }

    public function init(): void
    {
        // Validate every Font's /ToUnicode CMap before parent::init() invokes
        // Font::init() -> Font::loadTranslateTable().
        $this->validateFontCMaps();

        parent::init();
    }

    /**
     * PdfReader never uses XMP metadata, so avoid running PHP's XML parser on
     * untrusted /Type /Metadata streams.
     */
    public function extractXMPMetadata(string $content): void {}

    protected function buildDetails(): void
    {
        // Validate the page tree and /Contents budgets upfront so
        // PdfLimitException is never swallowed by parent::buildDetails()'s
        // broad catch (\Exception).
        try {
            $this->getPages();
        } catch (MissingCatalogException) {
            // Preserves parent behaviour for catalog-less documents.
        }

        parent::buildDetails();
    }

    /**
     * @return array<int, Page>
     *
     * @throws MissingCatalogException
     * @throws PdfLimitException
     */
    public function getPages()
    {
        if ($this->resolvedPages !== null) {
            return $this->resolvedPages;
        }

        /** @var SplObjectStorage<Pages, null> $visited */
        $visited = new SplObjectStorage;
        /** @var array<int, Page> $pages */
        $pages = [];
        $visits = 0;

        if ($this->hasObjectsByType('Catalog')) {
            $catalogues = $this->getObjectsByType('Catalog');
            $catalogue = reset($catalogues);

            if ($catalogue instanceof PDFObject) {
                $root = $catalogue->get('Pages');

                if ($root instanceof Pages) {
                    $this->collectPages($root, $visited, $pages, $visits);
                    $this->validatePageContents($pages);
                    $this->resolvedPages = $pages;

                    return $pages;
                }
            }
        }

        if ($this->hasObjectsByType('Pages')) {
            foreach ($this->getObjectsByType('Pages') as $node) {
                if ($node instanceof Pages && ! $visited->offsetExists($node)) {
                    $this->collectPages($node, $visited, $pages, $visits);
                }
            }

            $this->validatePageContents($pages);
            $this->resolvedPages = $pages;

            return $pages;
        }

        if ($this->hasObjectsByType('Page')) {
            $rawPages = array_values(array_filter(
                $this->getObjectsByType('Page'),
                static fn (mixed $object): bool => $object instanceof Page,
            ));

            if (count($rawPages) > $this->maxPages) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $this->validatePageContents($rawPages);
            $this->resolvedPages = $rawPages;

            return $rawPages;
        }

        throw new MissingCatalogException('Missing catalog.');
    }

    /**
     * Rejects oversized, wide-span, or huge-destination /ToUnicode CMap streams
     * before Font::loadTranslateTable() can iterate them into memory or static
     * Font::$uchrCache.
     */
    private function validateFontCMaps(): void
    {
        $totalBytes = 0;
        $totalEntries = 0;
        $maxDocumentEntries = max(
            $this->maxCmapEntries,
            min(self::MAX_TOTAL_CMAP_ENTRIES, $this->maxCmapEntries * 16),
        );

        foreach ($this->objects as $object) {
            if (! ($object instanceof Font) || ! $object->has('ToUnicode')) {
                continue;
            }

            $toUnicode = $object->get('ToUnicode');

            if (! method_exists($toUnicode, 'getContent')) {
                continue;
            }

            $content = $toUnicode->getContent();

            if (! is_string($content) || $content === '') {
                continue;
            }

            $length = strlen($content);

            if ($length > self::MAX_CMAP_BYTES_PER_FONT) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $totalBytes += $length;

            if ($totalBytes > self::MAX_TOTAL_CMAP_BYTES) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $fontEntries = 0;

            // Match Smalot\PdfParser\Font::loadTranslateTable()'s exact [ \r\n]+
            // delimiter so token boundaries can never desynchronize between
            // validation and execution.
            if (preg_match_all('/beginbfchar(?P<sections>.*?)endbfchar/s', $content, $bfcharSections)) {
                foreach ($bfcharSections['sections'] as $section) {
                    $count = preg_match_all(
                        '/<(?P<from>[0-9A-F]+)> *<(?P<to>[0-9A-F]+)>[ \r\n]+/is',
                        $section,
                        $bfchars,
                    );

                    if ($count === false || $count === 0) {
                        continue;
                    }

                    foreach ($bfchars['to'] as $toHex) {
                        if (strlen($toHex) > self::MAX_CMAP_DEST_HEX_CHARS) {
                            throw new PdfLimitException(__('imports.errors.file_too_large'));
                        }
                    }

                    $fontEntries += $count;
                    $totalEntries += $count;

                    if ($fontEntries > $this->maxCmapEntries || $totalEntries > $maxDocumentEntries) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }
                }
            }

            if (preg_match_all('/beginbfrange(?P<sections>.*?)endbfrange/s', $content, $bfrangeSections)) {
                foreach ($bfrangeSections['sections'] as $section) {
                    $matched = preg_match_all(
                        '/<(?P<from>[0-9A-F]+)> *<(?P<to>[0-9A-F]+)> *(?P<dest><[0-9A-F]+>|\[[\r\n<>0-9A-F ]+\])[ \r\n]+/is',
                        $section,
                        $bfranges,
                    );

                    if ($matched === false || $matched === 0) {
                        continue;
                    }

                    foreach ($bfranges['from'] as $index => $fromHex) {
                        $toHex = $bfranges['to'][$index];
                        $dest = $bfranges['dest'][$index];

                        if (preg_match('/^<(?P<offset>[0-9A-F]+)>$/i', $dest, $offsetMatch) === 1) {
                            $offsetHex = $offsetMatch['offset'];

                            if (strlen($offsetHex) > self::MAX_CMAP_DEST_HEX_CHARS) {
                                throw new PdfLimitException(__('imports.errors.file_too_large'));
                            }

                            if (strlen(ltrim($fromHex, '0')) > 8 || strlen(ltrim($toHex, '0')) > 8) {
                                throw new PdfLimitException(__('imports.errors.file_too_large'));
                            }

                            $charFrom = hexdec($fromHex);
                            $charTo = hexdec($toHex);

                            if (! is_int($charFrom) || ! is_int($charTo)) {
                                throw new PdfLimitException(__('imports.errors.file_too_large'));
                            }

                            if ($charTo < $charFrom) {
                                continue;
                            }

                            $span = ($charTo - $charFrom) + 1;
                            $destUnits = max(1, intdiv(strlen($offsetHex) + 3, 4));
                            $weightedSpan = $span * $destUnits;

                            if ($weightedSpan > $this->maxCmapEntries) {
                                throw new PdfLimitException(__('imports.errors.file_too_large'));
                            }

                            $fontEntries += $weightedSpan;
                            $totalEntries += $weightedSpan;
                        } else {
                            $arrayCount = preg_match_all('/<(?P<string>[0-9A-F]+)>/i', $dest, $arrayMatches);

                            if ($arrayCount === false || $arrayCount === 0) {
                                continue;
                            }

                            foreach ($arrayMatches['string'] as $destString) {
                                if (strlen($destString) > self::MAX_CMAP_DEST_HEX_CHARS) {
                                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                                }
                            }

                            $fontEntries += $arrayCount;
                            $totalEntries += $arrayCount;
                        }

                        if ($fontEntries > $this->maxCmapEntries || $totalEntries > $maxDocumentEntries) {
                            throw new PdfLimitException(__('imports.errors.file_too_large'));
                        }
                    }
                }
            }
        }
    }

    /**
     * Bounds /Contents array cardinality, aliased concatenated byte size per
     * page and across the document, Form XObject recursion/DAG fan-out, font
     * fallback cardinality, and quadratic content-stream patterns before
     * Page::getDataTm() runs.
     *
     * @param  array<int, Page>  $pages
     */
    private function validatePageContents(array $pages): void
    {
        $totalBytes = 0;
        $totalXObjectVisits = 0;
        /** @var array<int, true> $checkedStreams */
        $checkedStreams = [];

        foreach ($pages as $page) {
            $pageBytes = 0;
            $pageParenDepth = 0;

            self::assertBoundedPageFonts($page);

            $contents = $page->get('Contents');

            if ($contents instanceof ElementArray) {
                $rawItems = $contents->getRawContent();

                if (count($rawItems) > $this->maxPageContentsEntries) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                foreach ($rawItems as $item) {
                    $resolved = $item instanceof ElementXRef ? $this->getObjectById($item->getId()) : $item;
                    $this->chargeContentObject($resolved, $pageBytes, $totalBytes, $pageParenDepth, $checkedStreams);
                }
            } elseif ($contents instanceof PDFObject) {
                $elements = $contents->getHeader()->getElements();

                if ($elements !== [] && is_numeric(key($elements))) {
                    if (count($elements) > $this->maxPageContentsEntries) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }

                    foreach ($elements as $element) {
                        $resolved = $element instanceof ElementXRef ? $this->getObjectById($element->getId()) : $element;
                        $this->chargeContentObject($resolved, $pageBytes, $totalBytes, $pageParenDepth, $checkedStreams);
                    }
                } else {
                    $this->chargeContentObject($contents, $pageBytes, $totalBytes, $pageParenDepth, $checkedStreams);
                }
            } elseif (! ($contents instanceof ElementMissing) && ! ($contents instanceof ElementNull)) {
                $this->chargeContentObject($contents, $pageBytes, $totalBytes, $pageParenDepth, $checkedStreams);
            }

            /** @var array<int, true> $ancestors */
            $ancestors = [];

            foreach (self::extractChildXObjects($page) as $xObject) {
                $this->walkFormXObject(
                    $xObject,
                    $ancestors,
                    0,
                    $totalXObjectVisits,
                    $pageBytes,
                    $totalBytes,
                    $checkedStreams,
                );
            }
        }
    }

    /**
     * Walks a Form XObject's /Resources /XObject subgraph, rejecting cycles and
     * bounding depth and total visits so Form::getText()'s broken recursion
     * guard can never cause stack exhaustion or exponential DAG fan-out.
     *
     * @param  array<int, true>  $ancestors
     * @param  array<int, true>  $checkedStreams
     */
    private function walkFormXObject(
        PDFObject $xObject,
        array &$ancestors,
        int $depth,
        int &$totalXObjectVisits,
        int &$pageBytes,
        int &$totalBytes,
        array &$checkedStreams,
    ): void {
        $objectId = spl_object_id($xObject);

        if (isset($ancestors[$objectId])) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        if ($depth > self::MAX_XOBJECT_DEPTH || ++$totalXObjectVisits > self::MAX_XOBJECT_VISITS) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $formParenDepth = 0;
        $this->chargeContentObject($xObject, $pageBytes, $totalBytes, $formParenDepth, $checkedStreams);

        $ancestors[$objectId] = true;

        try {
            foreach (self::extractChildXObjects($xObject) as $child) {
                $this->walkFormXObject(
                    $child,
                    $ancestors,
                    $depth + 1,
                    $totalXObjectVisits,
                    $pageBytes,
                    $totalBytes,
                    $checkedStreams,
                );
            }
        } finally {
            unset($ancestors[$objectId]);
        }
    }

    /**
     * Extracts deduplicated child XObjects from a Page or Form XObject's
     * /Resources /XObject dictionary (Page::getXObjects() stores each entry
     * twice under raw and numeric-stripped keys).
     *
     * @return array<int, PDFObject>
     */
    private static function extractChildXObjects(PDFObject $container): array
    {
        $resources = $container->get('Resources');

        if ((! ($resources instanceof Header) && ! ($resources instanceof PDFObject)) || ! $resources->has('XObject')) {
            return [];
        }

        $xObjectEntry = $resources->get('XObject');

        if ($xObjectEntry instanceof Header) {
            $elements = $xObjectEntry->getElements();
        } elseif ($xObjectEntry instanceof PDFObject && $xObjectEntry->getHeader() !== null) {
            $elements = $xObjectEntry->getHeader()->getElements();
        } else {
            return [];
        }

        /** @var array<int, PDFObject> $unique */
        $unique = [];

        foreach ($elements as $candidate) {
            if ($candidate instanceof PDFObject) {
                $unique[spl_object_id($candidate)] = $candidate;
            }
        }

        return array_values($unique);
    }

    private static function assertBoundedPageFonts(Page $page): void
    {
        /** @var array<int, true> $uniqueFonts */
        $uniqueFonts = [];

        foreach ($page->getFonts() as $font) {
            $uniqueFonts[spl_object_id($font)] = true;

            if (count($uniqueFonts) > self::MAX_FONTS_PER_PAGE) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }
        }
    }

    /**
     * @param  array<int, true>  $checkedStreams
     */
    private function chargeContentObject(
        mixed $object,
        int &$pageBytes,
        int &$totalBytes,
        int &$parenDepth,
        array &$checkedStreams,
    ): void {
        if (! is_object($object) || ! method_exists($object, 'getContent')) {
            return;
        }

        $stream = $object->getContent();

        if (! is_string($stream)) {
            return;
        }

        $length = strlen($stream);
        $pageBytes += $length;
        $totalBytes += $length;

        if ($pageBytes > $this->maxPageContentBytes || $totalBytes > $this->maxTotalContentBytes) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $objectId = spl_object_id($object);

        if (! isset($checkedStreams[$objectId])) {
            $streamParenDelta = self::assertSafeContentStream($stream, $parenDepth);
            $checkedStreams[$objectId] = true;
            $parenDepth = $streamParenDelta;
        } else {
            // Re-scanning parenthesis delta on aliased streams catches unclosed
            // '(' that accumulates across concatenated /Contents references.
            $parenDepth = self::advanceParenDepth($stream, $parenDepth);
        }
    }

    /**
     * Rejects content-stream patterns that trigger quadratic regex or substr()
     * work in Smalot\PdfParser\PDFObject::formatContent() and getCommandsText():
     * deeply nested or unclosed parentheses, excessive escaped parens inside one
     * string, excessive marked-content dictionaries, inline images, Do fan-out,
     * and huge TJ arrays.
     */
    private static function assertSafeContentStream(string $stream, int $startingParenDepth): int
    {
        $length = strlen($stream);
        $parenDepth = $startingParenDepth;
        $escapedInString = 0;
        $totalEscapedParens = 0;
        $bracketStart = null;
        $markedContentDicts = 0;
        $inlineImages = 0;
        $doOperators = 0;

        // Do NOT skip '%' comments: PDFObject::formatContent() does not strip
        // PDF comments before scanning literal strings and operators.
        for ($i = 0; $i < $length; $i++) {
            $ch = $stream[$i];

            if ($parenDepth > 0) {
                if ($ch === '\\' && $i + 1 < $length) {
                    $next = $stream[$i + 1];

                    if ($next === '(' || $next === ')') {
                        if (++$escapedInString > self::MAX_ESCAPED_PARENS_PER_STRING || ++$totalEscapedParens > self::MAX_ESCAPED_PARENS_PER_STREAM) {
                            throw new PdfLimitException(__('imports.errors.file_too_large'));
                        }
                    }

                    $i++;

                    continue;
                }

                if ($ch === '(') {
                    if (++$parenDepth > self::MAX_CONTENT_PAREN_DEPTH) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }
                } elseif ($ch === ')') {
                    $parenDepth--;

                    if ($parenDepth === 0) {
                        $escapedInString = 0;
                    }
                }

                continue;
            }

            if ($ch === '(') {
                $escapedInString = 0;
                $parenDepth = 1;

                continue;
            }

            if ($ch === '[') {
                if ($bracketStart === null) {
                    $bracketStart = $i;
                }

                continue;
            }

            if ($ch === ']' && $bracketStart !== null) {
                if (($i - $bracketStart) > self::MAX_TJ_ARRAY_BYTES) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                $bracketStart = null;

                continue;
            }

            if ($ch === '<' && isset($stream[$i + 1]) && $stream[$i + 1] === '<') {
                if (++$markedContentDicts > self::MAX_MARKED_CONTENT_DICTS) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                $i++;

                continue;
            }

            if ($ch === 'B' && isset($stream[$i + 1]) && $stream[$i + 1] === 'I') {
                $prev = $i > 0 ? $stream[$i - 1] : ' ';
                $next = $i + 2 < $length ? $stream[$i + 2] : ' ';

                if (! ctype_alnum($prev) && $prev !== '/' && ! ctype_alnum($next)) {
                    if (++$inlineImages > self::MAX_INLINE_IMAGES_PER_STREAM) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }
                }
            } elseif ($ch === 'D' && isset($stream[$i + 1]) && $stream[$i + 1] === 'o') {
                $prev = $i > 0 ? $stream[$i - 1] : ' ';
                $next = $i + 2 < $length ? $stream[$i + 2] : ' ';

                if (! ctype_alnum($prev) && $prev !== '/' && ! ctype_alnum($next)) {
                    if (++$doOperators > self::MAX_DO_OPERATORS_PER_STREAM) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }
                }
            }
        }

        if ($bracketStart !== null && ($length - $bracketStart) > self::MAX_TJ_ARRAY_BYTES) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        return $parenDepth;
    }

    private static function advanceParenDepth(string $stream, int $parenDepth): int
    {
        $length = strlen($stream);

        for ($i = 0; $i < $length; $i++) {
            $ch = $stream[$i];

            if ($parenDepth > 0 && $ch === '\\') {
                $i++;

                continue;
            }

            if ($ch === '(') {
                if (++$parenDepth > self::MAX_CONTENT_PAREN_DEPTH) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }
            } elseif ($ch === ')' && $parenDepth > 0) {
                $parenDepth--;
            }
        }

        return $parenDepth;
    }

    /**
     * @param  SplObjectStorage<Pages, null>  $visited
     * @param  array<int, Page>  $pages
     * @param  array<string, Font>  $inheritedFonts
     */
    private function collectPages(
        Pages $node,
        SplObjectStorage $visited,
        array &$pages,
        int &$visits,
        array $inheritedFonts = [],
    ): void {
        // ISO 32000-1 §7.7.3 mandates a strict tree: visiting the same Pages
        // node twice signals either a cycle or an exponential DAG bomb.
        if ($visited->offsetExists($node)) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $visited->offsetSet($node);

        if (++$visits > $this->maxPageTreeVisits) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $fonts = $inheritedFonts;
        $nodeFonts = self::extractFonts($node);

        if ($nodeFonts !== []) {
            $fonts = array_merge($fonts, $nodeFonts);
        }

        foreach ($node->getPages(false) as $kid) {
            if ($kid instanceof Pages) {
                $this->collectPages($kid, $visited, $pages, $visits, $fonts);
            } elseif ($kid instanceof Page) {
                if (count($pages) >= $this->maxPages) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                if ($fonts !== []) {
                    $kid->setFonts($fonts);
                }

                $pages[] = $kid;
            }
        }
    }

    /**
     * Mirrors Pages::setupFonts() so fonts defined on intermediate Pages nodes
     * continue to flow down to leaf Page objects.
     *
     * @return array<string, Font>
     */
    private static function extractFonts(Pages $node): array
    {
        $resources = $node->get('Resources');

        if ((! ($resources instanceof Header) && ! ($resources instanceof PDFObject)) || ! $resources->has('Font')) {
            return [];
        }

        $fontEntry = $resources->get('Font');

        if ($fontEntry instanceof ElementMissing) {
            return [];
        }

        if ($fontEntry instanceof Header) {
            $elements = $fontEntry->getElements();
        } elseif ($fontEntry instanceof PDFObject && $fontEntry->getHeader() !== null) {
            $elements = $fontEntry->getHeader()->getElements();
        } else {
            return [];
        }

        $table = [];

        foreach ($elements as $id => $font) {
            if (! ($font instanceof Font)) {
                continue;
            }

            $idString = (string) $id;
            $table[$idString] = $font;

            $cleaned = preg_replace('/[^0-9.\-_]/', '', $idString);

            if ($cleaned !== null && $cleaned !== '') {
                $table[$cleaned] = $font;
            }
        }

        return $table;
    }
}
