<?php

namespace App\Imports\Support\Pdf;

use App\Imports\Exceptions\PdfLimitException;
use Exception;
use Smalot\PdfParser\RawData\FilterHelper;

/**
 * PDF stream filter decoder with strict cumulative memory and CPU bounds.
 *
 * Replaces Smalot\PdfParser's O(N^2) LZW substr() loop with a linear-time bit
 * cursor, rejects FlateDecode memory-limit hits immediately instead of
 * silently truncating via a temp file, and bounds ASCII85/RunLength expansion.
 */
final class BoundedFilterHelper extends FilterHelper
{
    /** @var array<int, string>|null */
    private static ?array $baseDictionary = null;

    private int $lzwSteps = 0;

    public function __construct(private readonly int $maxLzwSteps) {}

    public function resetBudget(): void
    {
        $this->lzwSteps = 0;
    }

    public function decodeFilter(string $filter, string $data, int $decodeMemoryLimit = 0): string
    {
        if ($decodeMemoryLimit <= 0) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        if ($filter === 'ASCII85Decode') {
            // Each 'z' expands to four NUL bytes and every 5 non-'z' bytes
            // expand to 4 bytes; bound before decoding to prevent peak-memory overshoot.
            $zCount = substr_count($data, 'z');
            $estimatedBytes = ($zCount * 4) + intdiv((strlen($data) - $zCount) * 4, 5);

            if (strlen($data) > ($decodeMemoryLimit * 2) + 4096 || $estimatedBytes > $decodeMemoryLimit) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $decoded = $this->decodeFilterASCII85Decode($data);

            if (strlen($decoded) > $decodeMemoryLimit) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            return $decoded;
        }

        if ($filter === 'ASCIIHexDecode') {
            if (strlen($data) > ($decodeMemoryLimit * 2) + 4096) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $decoded = $this->decodeFilterASCIIHexDecode($data);

            if (strlen($decoded) > $decodeMemoryLimit) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            return $decoded;
        }

        if ($filter === 'RunLengthDecode') {
            try {
                return $this->decodeFilterRunLengthDecode($data, $decodeMemoryLimit);
            } catch (Exception $exception) {
                if (str_contains(strtolower($exception->getMessage()), 'decode memory limit')) {
                    throw new PdfLimitException(__('imports.errors.file_too_large'), 0, $exception);
                }

                throw $exception;
            }
        }

        return parent::decodeFilter($filter, $data, $decodeMemoryLimit);
    }

    protected function decodeFilterFlateDecode(string $data, int $decodeMemoryLimit): string
    {
        if ($decodeMemoryLimit <= 0) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        $decoded = self::inflateBounded(static fn (): string|false => gzuncompress($data, $decodeMemoryLimit));

        if ($decoded === false) {
            // Raw deflate without zlib header, or a zlib stream missing its trailing Adler32.
            $decoded = self::inflateBounded(static fn (): string|false => gzinflate($data, $decodeMemoryLimit));

            if ($decoded === false && strlen($data) > 2) {
                $decoded = self::inflateBounded(static fn (): string|false => gzinflate(substr($data, 2), $decodeMemoryLimit));
            }
        }

        if ($decoded === false || $decoded === '') {
            throw new Exception('decodeFilterFlateDecode: invalid data');
        }

        return $decoded;
    }

    /**
     * Linear-time MSB-first LZW decoder (ISO 32000-1 §7.4.4, EarlyChange=1).
     *
     * Bounds both total decoded bytes and total LZW code iterations so
     * repeated clear-table (256) codes cannot spin the CPU while emitting zero
     * bytes.
     */
    protected function decodeFilterLZWDecode(string $data, int $decodeMemoryLimit = 0): string
    {
        $totalBits = strlen($data) * 8;
        $bitPos = 0;
        $bitlen = 9;
        $dix = 258;
        $dictionary = self::initialLzwDictionary();
        $prevIndex = 256;
        $decoded = '';

        while ($bitPos + $bitlen <= $totalBits) {
            if (++$this->lzwSteps > $this->maxLzwSteps) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }

            $code = self::readBits($data, $bitPos, $bitlen);
            $bitPos += $bitlen;

            if ($code === 257) {
                break;
            }

            if ($code === 256) {
                $bitlen = 9;
                $dix = 258;
                $prevIndex = 256;
                $dictionary = self::initialLzwDictionary();

                continue;
            }

            if ($prevIndex === 256) {
                if (! isset($dictionary[$code])) {
                    throw new Exception('decodeFilterLZWDecode: invalid code');
                }

                $decoded .= $dictionary[$code];
                $prevIndex = $code;
            } else {
                if (! isset($dictionary[$prevIndex])) {
                    throw new Exception('decodeFilterLZWDecode: invalid state');
                }

                if ($code < $dix && isset($dictionary[$code])) {
                    $entry = $dictionary[$code];
                    $decoded .= $entry;
                    $dicVal = $dictionary[$prevIndex].$entry[0];
                } elseif ($code === $dix) {
                    $dicVal = $dictionary[$prevIndex].$dictionary[$prevIndex][0];
                    $decoded .= $dicVal;
                } else {
                    throw new Exception('decodeFilterLZWDecode: invalid code');
                }

                if ($dix < 4096) {
                    $dictionary[$dix] = $dicVal;
                    $dix++;

                    if ($dix === 2047) {
                        $bitlen = 12;
                    } elseif ($dix === 1023) {
                        $bitlen = 11;
                    } elseif ($dix === 511) {
                        $bitlen = 10;
                    }
                }

                $prevIndex = $code;
            }

            if ($decodeMemoryLimit > 0 && strlen($decoded) > $decodeMemoryLimit) {
                throw new PdfLimitException(__('imports.errors.file_too_large'));
            }
        }

        return $decoded;
    }

    /**
     * Runs a zlib decompression call while intercepting warnings so a buffer
     * limit breach raises PdfLimitException instead of falling through to
     * silent truncation or a generic decode failure.
     *
     * @param  callable(): (string|false)  $inflate
     */
    private static function inflateBounded(callable $inflate): string|false
    {
        $hitLimit = false;

        set_error_handler(static function (int $severity, string $message) use (&$hitLimit): bool {
            $lower = strtolower($message);

            if (str_contains($lower, 'insufficient memory') || str_contains($lower, 'buffer error')) {
                $hitLimit = true;
            }

            return true;
        });

        try {
            $result = $inflate();
        } finally {
            restore_error_handler();
        }

        if ($result === false && $hitLimit) {
            throw new PdfLimitException(__('imports.errors.file_too_large'));
        }

        return $result;
    }

    /**
     * Returns the 256 single-byte LZW base table via O(1) copy-on-write so
     * repeated clear-table (256) codes cannot multiply work by 256x.
     *
     * @return array<int, string>
     */
    private static function initialLzwDictionary(): array
    {
        if (self::$baseDictionary === null) {
            $dictionary = [];

            for ($i = 0; $i < 256; $i++) {
                $dictionary[$i] = chr($i);
            }

            self::$baseDictionary = $dictionary;
        }

        return self::$baseDictionary;
    }

    private static function readBits(string $data, int $bitPos, int $bitlen): int
    {
        $byteIndex = intdiv($bitPos, 8);
        $bitOffset = $bitPos % 8;

        // At most 12 bits can span at most 3 consecutive bytes.
        $chunk = ord($data[$byteIndex]);
        $chunk = ($chunk << 8) | (isset($data[$byteIndex + 1]) ? ord($data[$byteIndex + 1]) : 0);
        $chunk = ($chunk << 8) | (isset($data[$byteIndex + 2]) ? ord($data[$byteIndex + 2]) : 0);

        $shift = 24 - $bitOffset - $bitlen;

        return ($chunk >> $shift) & ((1 << $bitlen) - 1);
    }
}
