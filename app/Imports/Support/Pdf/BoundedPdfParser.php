<?php

namespace App\Imports\Support\Pdf;

use App\Imports\Exceptions\PdfLimitException;
use Exception;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Element;
use Smalot\PdfParser\Element\ElementNumeric;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\PDFObject;

/**
 * PDF parser with cumulative stream decoding, object-count, ObjStm, LZW-step,
 * CMap, /Contents aliasing, and page-tree budgets.
 */
final class BoundedPdfParser extends Parser
{
    private const MAX_OBJSTM_ENTRY_BYTES = 128 * 1024;

    private const MAX_OBJSTM_CONTAINERS = 512;

    private readonly BoundedRawDataParser $boundedRawDataParser;

    private readonly int $maxNestingDepth;

    private int $parsedObjStmEntries = 0;

    /**
     * @param  array<string, bool>  $cfg
     */
    public function __construct(
        array $cfg,
        Config $config,
        private readonly int $maxDecodedBytes,
        private readonly int $maxObjects,
        private readonly int $maxPages,
        int $maxLzwSteps,
        private readonly int $maxCmapEntries = 4_096,
        private readonly int $maxPageContentsEntries = 256,
        private readonly int $maxPageContentBytes = 4 * 1024 * 1024,
    ) {
        parent::__construct($cfg, $config);

        $configuredDepth = $config->getMaxNestingDepth();
        $this->maxNestingDepth = $configuredDepth > 0 ? $configuredDepth : 64;

        $this->boundedRawDataParser = new BoundedRawDataParser(
            cfg: $cfg,
            config: $config,
            maxDecodedBytes: $maxDecodedBytes,
            maxObjects: $maxObjects,
            maxLzwSteps: $maxLzwSteps,
        );
        $this->rawDataParser = $this->boundedRawDataParser;
    }

    public function parseContent(string $content): Document
    {
        $this->boundedRawDataParser->resetBudget();
        $this->parsedObjStmEntries = 0;

        [$xref, $pdfData] = $this->boundedRawDataParser->parseHeaderAndXref($content);

        unset($content);

        if (isset($xref['trailer']['encrypt']) && ! $this->getConfig()->getIgnoreEncryption()) {
            throw new Exception('Secured pdf file are currently not supported.');
        }

        if (is_array($xref['xref'] ?? null) && count($xref['xref']) > $this->maxObjects) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $document = new BoundedPdfDocument(
            maxPages: $this->maxPages,
            maxPageTreeVisits: max(100, $this->maxPages * 4),
            maxCmapEntries: $this->maxCmapEntries,
            maxPageContentsEntries: $this->maxPageContentsEntries,
            maxPageContentBytes: min($this->maxPageContentBytes, $this->maxDecodedBytes),
            maxTotalContentBytes: $this->maxDecodedBytes,
        );
        $this->resetObjects();

        foreach ($this->boundedRawDataParser->iterateIndirectObjects($pdfData, $xref) as $id => $structure) {
            $this->parseObject($id, $structure, $document);

            if (count($this->objects) > $this->maxObjects) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }
        }

        if ($this->objects === []) {
            throw new Exception('Object list not found. Possible secured file.');
        }

        $document->setTrailer($this->parseTrailer($xref['trailer'], $document));
        $document->setObjects($this->objects);

        return $document;
    }

    /**
     * Bounds /Type /ObjStm extraction inside the loop and parses each sub-object
     * linearly through BoundedRawDataParser::parseRawSlice() (avoiding
     * Header::parse()'s O(N^2) regexes and unguarded recursion).
     *
     * @param  array<int, mixed>  $structure
     */
    protected function parseObject(string $id, array $structure, ?Document $document): void
    {
        /** @var array<int, mixed>|null $objStmDictTokens */
        $objStmDictTokens = null;

        foreach ($structure as $part) {
            if (! is_array($part)) {
                continue;
            }

            if (($part[0] ?? null) === '<<' && is_array($part[1] ?? null)) {
                $objStmDictTokens = self::isObjStmDictionary($part[1]) ? $part[1] : null;
            } elseif (($part[0] ?? null) === 'stream' && $objStmDictTokens !== null) {
                $header = $this->parseHeader($objStmDictTokens, $document);
                $content = isset($part[3][0]) && is_string($part[3][0])
                    ? $part[3][0]
                    : (is_string($part[1] ?? null) ? $part[1] : '');

                $this->extractObjectStream($header, $content, $document);

                return;
            }
        }

        parent::parseObject($id, $structure, $document);
    }

    private function extractObjectStream(Header $header, string $content, ?Document $document): void
    {
        if ($document === null) {
            return;
        }

        [$objectNumbers, $byteOffsets, $firstObjectOffset] = $this->extractObjectStreamIndex($header, $content);
        $body = substr($content, $firstObjectOffset);

        /** @var array<int, string> $table */
        $table = [];
        $maxIntDigits = strlen((string) PHP_INT_MAX);

        foreach ($byteOffsets as $key => $byteOffset) {
            $position = strlen($byteOffset) < $maxIntDigits ? (int) $byteOffset : PHP_INT_MAX;
            $table[$position] = $objectNumbers[$key];
        }

        ksort($table);

        $ids = array_values($table);
        $positions = array_keys($table);
        $bodyLength = strlen($body);

        foreach ($positions as $index => $position) {
            if (++$this->parsedObjStmEntries > $this->maxObjects) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $subId = $ids[$index].'_0';

            if (! isset($this->objects[$subId]) && count($this->objects) >= $this->maxObjects) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $nextPosition = $positions[$index + 1] ?? $bodyLength;
            $sliceLength = max(0, $nextPosition - $position);

            if ($sliceLength > self::MAX_OBJSTM_ENTRY_BYTES) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $subContent = substr($body, $position, $sliceLength);

            self::assertWithinNestingDepth($subContent, $this->maxNestingDepth);

            $subHeader = $this->parseObjStmHeader($subContent, $document);
            $this->objects[$subId] = PDFObject::factory($document, $subHeader, '', $this->getConfig());
        }
    }

    /**
     * Parses a single ObjStm object slice in linear O(N) time via
     * BoundedRawDataParser::parseRawSlice() rather than Header::parse().
     */
    private function parseObjStmHeader(string $subContent, Document $document): Header
    {
        $raw = $this->boundedRawDataParser->parseRawSlice($subContent);
        $type = is_string($raw[0] ?? null) ? $raw[0] : '';
        $value = $raw[1] ?? null;

        if ($type === '<<' && is_array($value)) {
            return $this->parseHeader($value, $document);
        }

        if ($type === '[' && is_array($value)) {
            $elements = [];

            foreach ($value as $subElement) {
                if (! is_array($subElement)) {
                    continue;
                }

                $subType = is_string($subElement[0] ?? null) ? $subElement[0] : null;
                $parsed = $this->parseHeaderElement($subType, $subElement[1] ?? null, $document);

                if ($parsed instanceof Element) {
                    $elements[] = $parsed;
                }
            }

            return new Header($elements, $document);
        }

        if ($type !== '' && $type !== 'null') {
            $element = $this->parseHeaderElement($type, $value, $document);

            if ($element instanceof Header) {
                return $element;
            }

            if ($element instanceof Element) {
                return new Header([$element], $document);
            }
        }

        return new Header([], $document);
    }

    /**
     * Scans the ObjStm (objectNumber, byteOffset) header pairs linearly while
     * aborting immediately if pair count exceeds maxObjects (avoiding
     * unbounded preg_match_all allocations).
     *
     * @return array{0: array<int, string>, 1: array<int, string>, 2: int}
     */
    private function extractObjectStreamIndex(Header $header, string $content): array
    {
        $contentLength = strlen($content);
        $first = $this->readObjectStreamInteger($header, 'First', $contentLength);
        $declaredN = $this->readObjectStreamInteger($header, 'N', $contentLength);

        if ($declaredN !== null && ($this->parsedObjStmEntries + $declaredN) > $this->maxObjects) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        // Fast path: when /First is valid and all pairs up to /First match /N,
        // avoid scanning object bodies that happen to start with integers.
        if ($first !== null) {
            [$firstNums, $firstOffsets, $consumed] = $this->scanIndexPairs(substr($content, 0, $first));

            if ($consumed === $first && ($declaredN === null || count($firstNums) === $declaredN)) {
                return [$firstNums, $firstOffsets, $first];
            }
        }

        [$objectNumbers, $byteOffsets, $length] = $this->scanIndexPairs($content);

        return [$objectNumbers, $byteOffsets, $length];
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, string>, 2: int}
     */
    private function scanIndexPairs(string $buffer): array
    {
        $length = strlen($buffer);
        $pos = 0;
        $objectNumbers = [];
        $byteOffsets = [];
        $whitespace = " \t\r\n\f\v\0";
        $digits = '0123456789';
        $remainingAllowed = max(0, $this->maxObjects - $this->parsedObjStmEntries);

        while ($pos < $length) {
            $ws1 = strspn($buffer, $whitespace, $pos);
            $num1Start = $pos + $ws1;
            $num1Len = strspn($buffer, $digits, $num1Start);

            if ($num1Len === 0) {
                break;
            }

            $ws2Start = $num1Start + $num1Len;
            $ws2 = strspn($buffer, $whitespace, $ws2Start);

            if ($ws2 === 0) {
                break;
            }

            $num2Start = $ws2Start + $ws2;
            $num2Len = strspn($buffer, $digits, $num2Start);

            if ($num2Len === 0) {
                break;
            }

            $afterNum2 = $num2Start + $num2Len;
            $ws3 = strspn($buffer, $whitespace, $afterNum2);

            $objectNumbers[] = substr($buffer, $num1Start, $num1Len);
            $byteOffsets[] = substr($buffer, $num2Start, $num2Len);
            $pos = $afterNum2 + $ws3;

            if (count($objectNumbers) > $remainingAllowed) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }
        }

        return [$objectNumbers, $byteOffsets, $pos];
    }

    private function readObjectStreamInteger(Header $header, string $name, int $max): ?int
    {
        $element = $header->get($name);

        if (! ($element instanceof ElementNumeric)) {
            return null;
        }

        $value = $element->getContent();

        if (! is_numeric($value)) {
            return null;
        }

        $intValue = (int) $value;

        return $intValue >= 0 && $intValue <= $max ? $intValue : null;
    }

    /**
     * Bounds raw dictionary (<< >>) and array ([ ]) nesting depth and container
     * count without skipping strings/comments so parser differentials cannot
     * smuggle deeply nested structures past the cap.
     */
    private static function assertWithinNestingDepth(string $content, int $maxDepth): void
    {
        $length = strlen($content);
        $depth = 0;
        $containers = 0;

        for ($i = 0; $i < $length; $i++) {
            $ch = $content[$i];

            if ($ch === '<' && isset($content[$i + 1]) && $content[$i + 1] === '<') {
                if (++$depth > $maxDepth || ++$containers > self::MAX_OBJSTM_CONTAINERS) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }
                $i++;

                continue;
            }

            if ($ch === '>' && isset($content[$i + 1]) && $content[$i + 1] === '>') {
                if ($depth > 0) {
                    $depth--;
                }
                $i++;

                continue;
            }

            if ($ch === '[') {
                if (++$depth > $maxDepth || ++$containers > self::MAX_OBJSTM_CONTAINERS) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }
            } elseif ($ch === ']' && $depth > 0) {
                $depth--;
            }
        }
    }

    /**
     * Checks raw dictionary tokens for /Type /ObjStm so non-ObjStm objects do
     * not parse their header twice.
     *
     * @param  array<int, mixed>  $tokens
     */
    private static function isObjStmDictionary(array $tokens): bool
    {
        foreach ($tokens as $k => $token) {
            if (
                is_array($token)
                && ($token[0] ?? null) === '/'
                && ($token[1] ?? null) === 'Type'
                && isset($tokens[$k + 1])
                && is_array($tokens[$k + 1])
                && ($tokens[$k + 1][0] ?? null) === '/'
                && ($tokens[$k + 1][1] ?? null) === 'ObjStm'
            ) {
                return true;
            }
        }

        return false;
    }

    private function resetObjects(): void
    {
        $this->objects = [];
    }
}
