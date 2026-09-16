<?php

namespace App\Imports\Support\Pdf;

use App\Imports\Exceptions\PdfLimitException;
use Exception;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\RawData\RawDataParser;

/**
 * Low-level PDF object reader enforcing cumulative decoded-byte, LZW-step,
 * object-element, and cross-reference budgets across every stream and xref
 * section in the document.
 *
 * Stock RawDataParser applies Config::getDecodeMemoryLimit() per stream in
 * isolation, only accounts for post-chain stream length, ignores overlapping
 * uncompressed streams, permits backward negative-/Length jumps and unbounded
 * /Prev chains, and decodes XRef stream /Columns, /W, and row counts before
 * BoundedPdfParser ever checks maxObjects. This subclass closes all of those
 * pre-check amplification paths and aborts immediately on any PdfLimitException.
 */
final class BoundedRawDataParser extends RawDataParser
{
    private const MAX_FILTERS_PER_STREAM = 4;

    private const MAX_XREF_COLUMNS = 64;

    private const MAX_XREF_FIELD_WIDTH = 8;

    private const MAX_XREF_ROW_WIDTH = 24;

    private const MAX_XREF_SECTIONS = 32;

    private const MAX_ELEMENTS_PER_OBJECT = 4_096;

    private int $decodedBytes = 0;

    private int $totalXrefRows = 0;

    private int $xrefSubsections = 0;

    private readonly bool $retainImageContent;

    private readonly Config $parserConfig;

    private readonly BoundedFilterHelper $boundedFilterHelper;

    /**
     * @param  array<string, bool>  $cfg
     */
    public function __construct(
        array $cfg,
        Config $config,
        private readonly int $maxDecodedBytes,
        private readonly int $maxObjects,
        int $maxLzwSteps,
    ) {
        parent::__construct($cfg, $config);

        $this->parserConfig = $config;
        $this->retainImageContent = $config->getRetainImageContent();
        $this->boundedFilterHelper = new BoundedFilterHelper($maxLzwSteps);
        $this->filterHelper = $this->boundedFilterHelper;
    }

    public function resetBudget(): void
    {
        $this->decodedBytes = 0;
        $this->totalXrefRows = 0;
        $this->xrefSubsections = 0;
        $this->boundedFilterHelper->resetBudget();
    }

    /**
     * Parses a single raw PDF value (dictionary, array, or scalar) in linear
     * time using the configured maxNestingDepth guard. Used by BoundedPdfParser
     * for /Type /ObjStm slices instead of Header::parse()'s O(N^2) regexes.
     *
     * @return array<int, mixed>
     */
    public function parseRawSlice(string $slice): array
    {
        if ($slice === '') {
            return ['', '', 0];
        }

        return $this->getRawObject($slice, 0);
    }

    /**
     * Sanitizes negative numeric /Length values in $headerDic before calling
     * parent::getRawObject() so stream parsing can never jump backwards in
     * $pdfData and spin getIndirectObject() forever.
     *
     * @param  array<int, mixed>|null  $headerDic
     * @return array<int, mixed>
     */
    protected function getRawObject(string $pdfData, int $offset = 0, ?array $headerDic = null, int $depth = 0): array
    {
        $dataLength = strlen($pdfData);

        if ($offset < 0 || $offset >= $dataLength) {
            return ['', '', max(0, $offset)];
        }

        $offset += strspn($pdfData, $this->parserConfig->getPdfWhitespaces(), $offset);

        if ($offset >= $dataLength) {
            return ['', '', $offset];
        }

        if ($headerDic !== null) {
            foreach ($headerDic as $i => $token) {
                if (
                    is_array($token)
                    && ($token[0] ?? null) === '/'
                    && ($token[1] ?? null) === 'Length'
                    && isset($headerDic[$i + 1])
                    && is_array($headerDic[$i + 1])
                    && ($headerDic[$i + 1][0] ?? null) === 'numeric'
                    && (int) ($headerDic[$i + 1][1] ?? 0) < 0
                ) {
                    $headerDic[$i + 1][1] = '0';
                }
            }
        }

        return parent::getRawObject($pdfData, $offset, $headerDic, $depth);
    }

    /**
     * Enforces strict forward offset progress, a per-object element cap, and
     * cumulative string-byte accounting when reading an indirect object.
     *
     * @param  array<mixed>  $xref
     * @return array<int, mixed>
     */
    protected function getIndirectObject(string $pdfData, array $xref, string $objRef, int $offset = 0, bool $decoding = true): array
    {
        $objRefArr = explode('_', $objRef);

        if (count($objRefArr) !== 2) {
            throw new Exception('Invalid object reference for $obj.');
        }

        $objHeaderLen = $this->getObjectHeaderLen($objRefArr);
        $offset += strspn($pdfData, $this->parserConfig->getPdfWhitespaces(), $offset);
        $offset += strspn($pdfData, '0', $offset);

        if (preg_match($this->getObjectHeaderPattern($objRefArr), substr($pdfData, $offset, $objHeaderLen)) === 0) {
            return ['null', 'null', $offset];
        }

        $offset += $objHeaderLen;
        $objContentArr = [];
        $i = 0;
        $header = null;

        do {
            $oldOffset = $offset;
            $element = $this->getRawObject($pdfData, $offset, $header !== null && is_array($header[1] ?? null) ? $header[1] : null);
            $offset = (int) ($element[2] ?? $oldOffset);

            if ($decoding && ($element[0] ?? null) === 'stream' && $header !== null && is_array($header[1] ?? null)) {
                $element[3] = $this->decodeStream($pdfData, $xref, $header[1], is_string($element[1] ?? null) ? $element[1] : '');
            } elseif ((($element[0] ?? null) === '(' || ($element[0] ?? null) === '<') && is_string($element[1] ?? null)) {
                // Charge top-level raw strings so overlapping string objects
                // across indirect entries cannot amplify retained memory.
                $this->chargeDecodedBytes(strlen($element[1]));
            }

            $objContentArr[$i] = $element;
            $header = ($element[0] ?? null) === '<<' ? $element : null;
            $i++;

            if ($i > self::MAX_ELEMENTS_PER_OBJECT) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }
        } while (($element[0] ?? null) !== 'endobj' && $offset > $oldOffset);

        array_pop($objContentArr);

        return $objContentArr;
    }

    /**
     * Bounds /Prev cross-reference chain depth and releases temporary CRLF
     * normalized copies before recursing into decodeXrefStream().
     *
     * @param  array<mixed>  $xref
     * @param  array<int, int>  $visitedOffsets
     * @return array<mixed>
     */
    protected function getXrefData(string $pdfData, int $offset = 0, array $xref = [], array $visitedOffsets = []): array
    {
        if ($offset < 0) {
            throw new Exception('Invalid xref offset');
        }

        if (in_array($offset, $visitedOffsets, true)) {
            return $xref;
        }

        if (count($visitedOffsets) >= self::MAX_XREF_SECTIONS) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $visitedOffsets[] = $offset;
        $bumpOffset = $offset;
        $pdfLength = strlen($pdfData);

        while ($bumpOffset < $pdfLength && preg_match('/\s/', $pdfData[$bumpOffset]) === 1) {
            $bumpOffset++;
        }

        $startxrefPreg = preg_match_all(
            '/(?<=[\r\n])startxref[\s]*[\r\n]+([0-9]+)[\s]*[\r\n]+%%EOF/i',
            $pdfData,
            $startxrefMatches,
            PREG_SET_ORDER,
            $offset,
        );

        if ($startxrefPreg === 0 || $startxrefPreg === false) {
            throw new Exception('Unable to find startxref');
        } elseif ($offset === 0) {
            $startxref = (int) $startxrefMatches[count($startxrefMatches) - 1][1];
        } elseif (strpos($pdfData, 'xref', $bumpOffset) === $bumpOffset) {
            $startxref = $bumpOffset;
        } elseif (preg_match('/([0-9]+[\s][0-9]+[\s]obj)/i', $pdfData, $matches, 0, $bumpOffset) === 1) {
            $startxref = $bumpOffset;
        } else {
            $startxref = (int) $startxrefMatches[0][1];
        }

        if ($startxref < 0 || $startxref > $pdfLength) {
            throw new Exception('Unable to find xref (PDF corrupted?)');
        }

        if (strpos($pdfData, 'xref', $startxref) === $startxref) {
            $xref = $this->decodeXref($pdfData, $startxref, $xref, $visitedOffsets);
        } else {
            // Check CRLF line-ending mismatch in an isolated scope so a full
            // copy of $pdfData never remains live on the stack during /Prev recursion.
            $isUnixXref = false;

            if (str_contains($pdfData, "\r\n")) {
                $pdfDataUnix = str_replace("\r\n", "\n", $pdfData);
                $isUnixXref = $startxref < strlen($pdfDataUnix) && strpos($pdfDataUnix, 'xref', $startxref) === $startxref;
                unset($pdfDataUnix);
            }

            if ($isUnixXref) {
                $xref = ['Unix' => true];
            } else {
                $xref = $this->decodeXrefStream($pdfData, $startxref, $xref, $visitedOffsets);
            }
        }

        if (empty($xref)) {
            throw new Exception('Unable to find xref');
        }

        return $xref;
    }

    /**
     * @param  array<mixed>  $xref
     * @param  array<int, mixed>  $sdic
     * @return array{0: string, 1: array<int, string>}
     */
    protected function decodeStream(string $pdfData, array $xref, array $sdic, string $stream): array
    {
        $slength = strlen($stream);

        if ($slength <= 0) {
            return ['', []];
        }

        if (! $this->retainImageContent && self::isImageStream($sdic)) {
            return ['', []];
        }

        $filters = [];

        foreach ($sdic as $k => $v) {
            if (! is_array($v) || ($v[0] ?? null) !== '/') {
                continue;
            }

            if ($v[1] === 'Length' && isset($sdic[$k + 1]) && is_array($sdic[$k + 1]) && ($sdic[$k + 1][0] ?? null) === 'numeric') {
                $declength = (int) $sdic[$k + 1][1];

                if ($declength >= 0 && $declength < $slength) {
                    $stream = substr($stream, 0, $declength);
                    $slength = $declength;
                }
            } elseif ($v[1] === 'Filter' && isset($sdic[$k + 1])) {
                $objval = $this->getObjectVal($pdfData, $xref, $sdic[$k + 1]);

                if (($objval[0] ?? null) === '/') {
                    $filters[] = (string) $objval[1];
                } elseif (($objval[0] ?? null) === '[' && is_array($objval[1] ?? null)) {
                    foreach ($objval[1] as $flt) {
                        if (is_array($flt) && ($flt[0] ?? null) === '/') {
                            $filters[] = (string) $flt[1];
                        }
                    }
                }
            }
        }

        if (count($filters) > self::MAX_FILTERS_PER_STREAM) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $remainingFilters = [];
        $chargedAnyStage = false;

        foreach ($filters as $filter) {
            if (in_array($filter, $this->filterHelper->getAvailableFilters(), true)) {
                $remainingBudget = $this->maxDecodedBytes - $this->decodedBytes;

                if ($remainingBudget <= 0) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                try {
                    $stream = $this->filterHelper->decodeFilter($filter, $stream, $remainingBudget);
                } catch (PdfLimitException $exception) {
                    throw $exception;
                } catch (Exception $exception) {
                    $message = $exception->getMessage();

                    if (
                        (($message !== '' && $message[0] === '~') && ! $this->cfg['ignore_missing_filter_decoders'])
                        || (($message === '' || $message[0] !== '~') && ! $this->cfg['ignore_filter_decoding_errors'])
                    ) {
                        throw new Exception($message, 0, $exception);
                    }

                    continue;
                }

                // Charge decoded bytes at every filter stage so a pipeline like
                // [/FlateDecode /LZWDecode] that expands megabytes and then
                // emits an empty string cannot bypass the cumulative budget.
                $this->chargeDecodedBytes(strlen($stream));
                $chargedAnyStage = true;
            } else {
                $remainingFilters[] = $filter;
            }
        }

        // Charge unfiltered (or unknown-filter) streams too so overlapping
        // indirect objects sharing one raw payload cannot amplify memory past
        // maxDecodedBytes.
        if (! $chargedAnyStage) {
            $this->chargeDecodedBytes(strlen($stream));
        }

        return [$stream, $remainingFilters];
    }

    /**
     * Bounds classic text XRef tables while reading so huge tables fail before
     * returning to BoundedPdfParser.
     *
     * @param  array<mixed>  $xref
     * @param  array<int, int>  $visitedOffsets
     * @return array<mixed>
     */
    protected function decodeXref(string $pdfData, int $startxref, array $xref = [], array $visitedOffsets = []): array
    {
        $startxref += 4;
        $offset = $startxref + strspn($pdfData, $this->parserConfig->getPdfWhitespaces(), $startxref);
        $objNum = 0;

        if (! isset($xref['xref']) || ! is_array($xref['xref'])) {
            $xref['xref'] = [];
        }

        $maxSubsections = max(64, $this->maxObjects);

        while (preg_match('/([0-9]+)[\x20]([0-9]+)[\x20]?([nf]?)(\r\n|[\x20]?[\r\n])/', $pdfData, $matches, PREG_OFFSET_CAPTURE, $offset) > 0) {
            if ($matches[0][1] !== $offset) {
                break;
            }

            $offset += strlen($matches[0][0]);

            if ($matches[3][0] === 'n') {
                $this->chargeXrefRows(1);
                $index = $objNum.'_'.(int) $matches[2][0];

                if (! isset($xref['xref'][$index])) {
                    $xref['xref'][$index] = (int) $matches[1][0];

                    if (count($xref['xref']) > $this->maxObjects) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }
                }

                $objNum++;
            } elseif ($matches[3][0] === 'f') {
                $this->chargeXrefRows(1);
                $objNum++;
            } else {
                if (++$this->xrefSubsections > $maxSubsections) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                $objNum = (int) $matches[1][0];
            }
        }

        if (preg_match('/trailer[\s]*<<(.*)>>/isU', $pdfData, $matches, PREG_OFFSET_CAPTURE, $offset) > 0) {
            $trailerData = $matches[1][0];

            if (! isset($xref['trailer']) || empty($xref['trailer'])) {
                $xref['trailer'] = [];

                if (preg_match('/Size[\s]+([0-9]+)/i', $trailerData, $m) > 0) {
                    $xref['trailer']['size'] = (int) $m[1];
                }
                if (preg_match('/Root[\s]+([0-9]+)[\s]+([0-9]+)[\s]+R/i', $trailerData, $m) > 0) {
                    $xref['trailer']['root'] = (int) $m[1].'_'.(int) $m[2];
                }
                if (preg_match('/Encrypt[\s]+([0-9]+)[\s]+([0-9]+)[\s]+R/i', $trailerData, $m) > 0) {
                    $xref['trailer']['encrypt'] = (int) $m[1].'_'.(int) $m[2];
                }
                if (preg_match('/Info[\s]+([0-9]+)[\s]+([0-9]+)[\s]+R/i', $trailerData, $m) > 0) {
                    $xref['trailer']['info'] = (int) $m[1].'_'.(int) $m[2];
                }
                if (preg_match('/ID[\s]*[\[][\s]*[<]([^>]*)[>][\s]*[<]([^>]*)[>]/i', $trailerData, $m) > 0) {
                    $xref['trailer']['id'] = [$m[1], $m[2]];
                }
            }

            if (preg_match('/Prev[\s]+([0-9]+)/i', $trailerData, $m) > 0) {
                $prevOffset = (int) $m[1];

                if ($prevOffset > 0) {
                    $xref = $this->getXrefData($pdfData, $prevOffset, $xref, $visitedOffsets);
                }
            }
        } else {
            throw new Exception('Unable to find trailer');
        }

        return $xref;
    }

    /**
     * Bounds Cross-Reference Stream /Columns, /W, /Index, and row counts before
     * any array_fill(), unpack(), or array_chunk() allocation runs.
     *
     * @param  array<mixed>  $xref
     * @param  array<int, int>  $visitedOffsets
     * @return array<mixed>
     */
    protected function decodeXrefStream(string $pdfData, int $startxref, array $xref = [], array $visitedOffsets = []): array
    {
        $xrefobj = $this->getRawObject($pdfData, $startxref);
        $xrefcrs = $this->getIndirectObject($pdfData, $xref, (string) $xrefobj[1], $startxref, true);

        if (! isset($xref['trailer']) || empty($xref['trailer'])) {
            $xref['trailer'] = [];
            $filltrailer = true;
        } else {
            $filltrailer = false;
        }

        if (! isset($xref['xref']) || ! is_array($xref['xref'])) {
            $xref['xref'] = [];
        }

        $validCrs = false;
        $columns = 0;
        $predictor = null;
        $prevxref = null;
        /** @var array<int, array{0: int, 1: int}>|null $indexBlocks */
        $indexBlocks = null;
        /** @var array<int, int> $wb */
        $wb = [];

        $sarr = is_array($xrefcrs[0][1] ?? null) ? $xrefcrs[0][1] : [];

        foreach ($sarr as $k => $v) {
            if (! is_array($v) || ($v[0] ?? null) !== '/') {
                continue;
            }

            if (
                $v[1] === 'Type'
                && isset($sarr[$k + 1])
                && is_array($sarr[$k + 1])
                && ($sarr[$k + 1][0] ?? null) === '/'
                && ($sarr[$k + 1][1] ?? null) === 'XRef'
            ) {
                $validCrs = true;
            } elseif ($v[1] === 'Index' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && is_array($sarr[$k + 1][1] ?? null)) {
                $rawIndex = $sarr[$k + 1][1];

                if (count($rawIndex) > $this->maxObjects * 2) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                $indexBlocks = [];
                $rawIndexCount = count($rawIndex);

                for ($m = 0; $m + 1 < $rawIndexCount; $m += 2) {
                    $firstObj = (int) ($rawIndex[$m][1] ?? 0);
                    $blockCount = (int) ($rawIndex[$m + 1][1] ?? 0);

                    if ($blockCount > 0) {
                        $indexBlocks[] = [$firstObj, $blockCount];
                    }
                }
            } elseif ($v[1] === 'Prev' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && ($sarr[$k + 1][0] ?? null) === 'numeric') {
                $prevxref = (int) $sarr[$k + 1][1];
            } elseif ($v[1] === 'W' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && is_array($sarr[$k + 1][1] ?? null)) {
                $rawW = $sarr[$k + 1][1];

                if (count($rawW) !== 3) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                for ($c = 0; $c < 3; $c++) {
                    $width = (int) ($rawW[$c][1] ?? -1);

                    if ($width < 0 || $width > self::MAX_XREF_FIELD_WIDTH) {
                        throw new PdfLimitException(__('imports.errors.file_too_large'));
                    }

                    $wb[$c] = $width;
                }

                if (array_sum($wb) > self::MAX_XREF_ROW_WIDTH) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }
            } elseif ($v[1] === 'DecodeParms' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && is_array($sarr[$k + 1][1] ?? null)) {
                $decpar = $sarr[$k + 1][1];

                foreach ($decpar as $kdc => $vdc) {
                    if (! is_array($vdc) || ($vdc[0] ?? null) !== '/') {
                        continue;
                    }

                    if (
                        $vdc[1] === 'Columns'
                        && isset($decpar[$kdc + 1])
                        && is_array($decpar[$kdc + 1])
                        && ($decpar[$kdc + 1][0] ?? null) === 'numeric'
                    ) {
                        $columns = (int) $decpar[$kdc + 1][1];
                    } elseif (
                        $vdc[1] === 'Predictor'
                        && isset($decpar[$kdc + 1])
                        && is_array($decpar[$kdc + 1])
                        && ($decpar[$kdc + 1][0] ?? null) === 'numeric'
                    ) {
                        $predictor = (int) $decpar[$kdc + 1][1];
                    }
                }
            } elseif ($filltrailer) {
                if ($v[1] === 'Size' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && ($sarr[$k + 1][0] ?? null) === 'numeric') {
                    $xref['trailer']['size'] = $sarr[$k + 1][1];
                } elseif ($v[1] === 'Root' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && ($sarr[$k + 1][0] ?? null) === 'objref') {
                    $xref['trailer']['root'] = $sarr[$k + 1][1];
                } elseif ($v[1] === 'Info' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && ($sarr[$k + 1][0] ?? null) === 'objref') {
                    $xref['trailer']['info'] = $sarr[$k + 1][1];
                } elseif ($v[1] === 'Encrypt' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && ($sarr[$k + 1][0] ?? null) === 'objref') {
                    $xref['trailer']['encrypt'] = $sarr[$k + 1][1];
                } elseif ($v[1] === 'ID' && isset($sarr[$k + 1]) && is_array($sarr[$k + 1]) && is_array($sarr[$k + 1][1] ?? null)) {
                    $xref['trailer']['id'] = [
                        $sarr[$k + 1][1][0][1] ?? '',
                        $sarr[$k + 1][1][1][1] ?? '',
                    ];
                }
            }
        }

        if ($validCrs && isset($xrefcrs[1][3][0]) && is_string($xrefcrs[1][3][0])) {
            if (count($wb) !== 3) {
                throw new Exception('Invalid XRef stream /W entry');
            }

            $streamBytes = $xrefcrs[1][3][0];
            $streamLength = strlen($streamBytes);
            /** @var array<int, array<int, int>> $ddata */
            $ddata = [];

            // ISO 32000-1 Table 8: /Predictor 1 means "no prediction".
            if ($predictor !== null && $predictor !== 1) {
                if ($predictor < 10 || $predictor > 15) {
                    throw new Exception('Unsupported XRef predictor: '.$predictor);
                }

                if ($columns < 0 || $columns > self::MAX_XREF_COLUMNS) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                $rowlen = $columns + 1;

                if ($streamLength > 0) {
                    $rowCount = intdiv($streamLength + $rowlen - 1, $rowlen);
                    $this->chargeXrefRows($rowCount);

                    $unpacked = unpack('C*', $streamBytes);

                    if ($unpacked === false) {
                        throw new Exception('Unable to unpack XRef stream');
                    }

                    $rows = array_chunk($unpacked, $rowlen);
                    $prevRow = array_fill(0, $rowlen, 0);

                    foreach ($rows as $k => $row) {
                        $ddata[$k] = [];
                        $rowPredictor = 10 + ($row[0] ?? 0);

                        for ($i = 1; $i <= $columns; $i++) {
                            $j = $i - 1;
                            $rawByte = $row[$i] ?? 0;
                            $rowUp = $prevRow[$j] ?? 0;

                            if ($i === 1) {
                                $rowLeft = 0;
                                $rowUpleft = 0;
                            } else {
                                $rowLeft = $ddata[$k][$j - 1] ?? 0;
                                $rowUpleft = $prevRow[$j - 1] ?? 0;
                            }

                            $ddata[$k][$j] = match ($rowPredictor) {
                                10 => $rawByte,
                                11 => ($rawByte + $rowLeft) & 0xFF,
                                12 => ($rawByte + $rowUp) & 0xFF,
                                13 => ($rawByte + intdiv($rowLeft + $rowUp, 2)) & 0xFF,
                                14 => self::paethUnpredict($rawByte, $rowLeft, $rowUp, $rowUpleft),
                                default => throw new Exception('Unknown PNG predictor: '.$rowPredictor),
                            };
                        }

                        $prevRow = $ddata[$k];
                    }
                }
            } else {
                $rowlen = array_sum($wb);

                if ($rowlen > 0 && $streamLength > 0) {
                    $rowCount = intdiv($streamLength + $rowlen - 1, $rowlen);
                    $this->chargeXrefRows($rowCount);

                    $unpacked = unpack('C*', $streamBytes);

                    if ($unpacked === false) {
                        throw new Exception('Unable to unpack XRef stream');
                    }

                    $ddata = array_chunk($unpacked, $rowlen);
                }
            }

            /** @var array<int, array{0: int, 1: int, 2: int}> $decodedRows */
            $decodedRows = [];

            foreach ($ddata as $k => $row) {
                $entry = [$wb[0] === 0 ? 1 : 0, 0, 0];
                $i = 0;

                for ($c = 0; $c < 3; $c++) {
                    for ($b = 0; $b < $wb[$c]; $b++) {
                        if (isset($row[$i])) {
                            $entry[$c] += ($row[$i] << (($wb[$c] - 1 - $b) * 8));
                        }
                        $i++;
                    }
                }

                $decodedRows[$k] = $entry;
            }

            $objNum = ($indexBlocks !== null && $indexBlocks !== []) ? $indexBlocks[0][0] : 0;

            foreach ($decodedRows as $row) {
                switch ($row[0]) {
                    case 0:
                        break;

                    case 1:
                        $index = $objNum.'_'.$row[2];

                        if (! isset($xref['xref'][$index])) {
                            $xref['xref'][$index] = $row[1];
                        }
                        break;

                    case 2:
                        $index = $row[1].'_0_'.$row[2];
                        $xref['xref'][$index] = -1;
                        break;

                    default:
                        break;
                }

                if (count($xref['xref']) > $this->maxObjects) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'));
                }

                $objNum++;

                if ($indexBlocks !== null && $indexBlocks !== []) {
                    [$blockStart, $remaining] = $indexBlocks[0];
                    $remaining--;

                    if ($remaining <= 0) {
                        array_shift($indexBlocks);

                        if ($indexBlocks !== []) {
                            $objNum = $indexBlocks[0][0];
                        } else {
                            $indexBlocks = null;
                        }
                    } else {
                        $indexBlocks[0] = [$blockStart, $remaining];
                    }
                }
            }
        }

        if ($prevxref !== null && $prevxref > 0) {
            $xref = $this->getXrefData($pdfData, $prevxref, $xref, $visitedOffsets);
        }

        return $xref;
    }

    private function chargeDecodedBytes(int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $this->decodedBytes += $bytes;

        if ($this->decodedBytes > $this->maxDecodedBytes) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }
    }

    private function chargeXrefRows(int $rows): void
    {
        $this->totalXrefRows += $rows;

        // Object 0 is the standard free head entry, so a valid PDF with
        // maxObjects live objects can carry up to maxObjects + 1 xref rows.
        if ($this->totalXrefRows > $this->maxObjects + 1) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }
    }

    private static function paethUnpredict(int $rawByte, int $left, int $up, int $upleft): int
    {
        $p = $left + $up - $upleft;
        $pa = abs($p - $left);
        $pb = abs($p - $up);
        $pc = abs($p - $upleft);

        $predictor = match (min($pa, $pb, $pc)) {
            $pa => $left,
            $pb => $up,
            default => $upleft,
        };

        return ($rawByte + $predictor) & 0xFF;
    }

    /**
     * @param  array<int, mixed>  $sdic
     */
    private static function isImageStream(array $sdic): bool
    {
        foreach ($sdic as $k => $v) {
            if (
                is_array($v)
                && ($v[0] ?? null) === '/'
                && ($v[1] ?? null) === 'Subtype'
                && isset($sdic[$k + 1])
                && is_array($sdic[$k + 1])
                && ($sdic[$k + 1][0] ?? null) === '/'
                && ($sdic[$k + 1][1] ?? null) === 'Image'
            ) {
                return true;
            }
        }

        return false;
    }
}
