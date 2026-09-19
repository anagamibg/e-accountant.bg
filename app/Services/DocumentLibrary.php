<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OverflowException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * The company's folder of customer documents.
 *
 * Files are filed by month on disk as well as in the database — a folder per
 * month is how the firm already organises paperwork, and it means a folder
 * lifted off the server is still readable without the portal.
 *
 * The stored name is the framework's random one; the name the customer's
 * computer used is kept in the row and put back on download. A filename
 * arrives from a browser and must never decide a path.
 */
class DocumentLibrary
{
    public function store(
        Company $company,
        User $uploader,
        UploadedFile $file,
        DocumentType $type,
        int $year,
        int $month,
        ?string $note = null,
    ): Document {
        $path = $file->store($this->directory($company, $year, $month), 'private');

        if (! is_string($path)) {
            throw new RuntimeException('The uploaded document could not be stored.');
        }

        try {
            $detected = $file->getMimeType();
            $mime = is_string($detected) && $detected !== ''
                ? $detected
                : $file->getClientMimeType();

            return Document::create([
                'company_id' => $company->getKey(),
                'uploaded_by' => $uploader->getKey(),
                'type' => $type,
                'period_year' => $year,
                'period_month' => $month,
                'original_filename' => self::safeName($file->getClientOriginalName()),
                'file_path' => $path,
                'file_size' => (int) $file->getSize(),
                'file_hash' => (string) hash_file('sha256', Storage::disk('private')->path($path)),
                'mime_type' => $mime !== '' ? mb_substr($mime, 0, 150) : null,
                'note' => $note,
            ]);
        } catch (Throwable $exception) {
            try {
                Storage::disk('private')->delete($path);
            } catch (Throwable) {
                // Keep the original persistence failure visible if cleanup also fails.
            }

            throw $exception;
        }
    }

    public function delete(Document $document): void
    {
        Storage::disk('private')->delete($document->file_path);

        $document->delete();
    }

    /** Storage-relative folder holding one month's documents. */
    public function directory(Company $company, int $year, int $month): string
    {
        return sprintf('companies/%d/documents/%04d/%02d', $company->getKey(), $year, $month);
    }

    /**
     * Zips a company's documents for downloading in one go.
     *
     * Everything lands under the company's name, then the year, then the
     * month: unzipped next to last month's download it stays sorted, and a
     * folder that says whose paperwork it is survives being forwarded on.
     * The archive is the same shape whether it holds one month or three
     * years, because a reader should not have to learn two of them.
     *
     * Temporary archives live in an owner-only directory inside the private
     * disk rather than the shared system /tmp, and are unlinked on every
     * error or empty-archive path so interrupted builds never strand customer
     * paperwork on disk.
     *
     * @param  iterable<int, Document>  $documents
     * @return array{path: string|null, entries: int}
     *
     * @throws OverflowException when the documents exceed the synchronous archive caps
     */
    public function archive(Company $company, iterable $documents): array
    {
        $directory = $this->archiveTempDirectory();
        $path = tempnam($directory, 'ea-documents-');

        if ($path === false) {
            throw new RuntimeException('The archive temporary file could not be created.');
        }

        // PHP's tempnam() silently falls back to sys_get_temp_dir() if its
        // target directory is unwritable; refuse any file outside our private tmp.
        $resolvedDirectory = realpath($directory) ?: $directory;
        $resolvedPath = realpath($path) ?: $path;

        if (! str_starts_with($resolvedPath, $resolvedDirectory.DIRECTORY_SEPARATOR)) {
            @unlink($path);

            throw new RuntimeException('The archive temporary file fell outside the private directory.');
        }

        $zip = $this->makeZipArchive();
        $opened = false;

        try {
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The archive could not be created.');
            }

            $opened = true;
            $disk = Storage::disk('private');
            $root = self::safeName($company->name);
            $maxFiles = (int) config('accounting.documents.archive_max_files', 200);
            $maxBytes = (int) config('accounting.documents.archive_max_bytes', 100 * 1024 * 1024);
            $used = [];
            $entries = 0;
            $totalBytes = 0;

            foreach ($documents as $document) {
                if (! $disk->exists($document->file_path)) {
                    continue;
                }

                if ($maxFiles > 0 && $entries >= $maxFiles) {
                    throw new OverflowException('The archive exceeds the maximum file count.');
                }

                $absolutePath = $disk->path($document->file_path);
                $diskSize = @filesize($absolutePath);
                $totalBytes += is_int($diskSize) ? $diskSize : max(0, (int) $document->file_size);

                if ($maxBytes > 0 && $totalBytes > $maxBytes) {
                    throw new OverflowException('The archive exceeds the maximum total size.');
                }

                $name = sprintf(
                    '%s/%04d/%02d/%s',
                    $root,
                    $document->period_year,
                    $document->period_month,
                    self::safeName($document->original_filename),
                );

                if (! $zip->addFile($absolutePath, $this->unique($name, $used))) {
                    throw new RuntimeException('A document could not be added to the archive.');
                }

                $entries++;
            }

            if ($entries === 0) {
                $zip->close();
                $opened = false;

                if (is_file($path)) {
                    @unlink($path);
                }

                return ['path' => null, 'entries' => 0];
            }

            if (! $zip->close()) {
                $opened = false;

                throw new RuntimeException('The archive could not be finalised.');
            }

            $opened = false;
            @chmod($path, 0600);

            return ['path' => $path, 'entries' => $entries];
        } catch (Throwable $exception) {
            if ($opened) {
                @$zip->close();
            }

            if (is_file($path)) {
                @unlink($path);
            }

            throw $exception;
        }
    }

    /**
     * Private directory holding temporary ZIP archives before streaming.
     *
     * Resolves to storage/app/private/tmp on the real disk and stays isolated
     * inside the fake private disk during tests.
     */
    public function archiveTempDirectory(): string
    {
        $directory = Storage::disk('private')->path('tmp');

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The archive temporary directory could not be created.');
        }

        @chmod($directory, 0700);

        return $directory;
    }

    protected function makeZipArchive(): ZipArchive
    {
        return new ZipArchive;
    }

    /**
     * A filename that cannot point anywhere but at itself.
     *
     * Only the name is kept — never a path — ASCII control bytes are removed
     * so Content-Disposition headers never reject a single-file download, and
     * the length cap is applied before the dot-only check while preserving the
     * file extension.
     */
    public static function safeName(string $name, string $fallback = 'document', int $maxLength = 180): string
    {
        $name = str_replace(["\r", "\n", "\t"], ' ', $name);
        $name = preg_replace('/[\x00-\x1F\x7F]+/', '', $name) ?? $name;
        $name = str_replace(['/', '\\'], '-', basename(str_replace('\\', '/', $name)));
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        if (mb_strlen($name, 'UTF-8') > $maxLength) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);

            if ($extension !== '' && mb_strlen($extension, 'UTF-8') <= 16) {
                $stemLength = max(0, $maxLength - mb_strlen($extension, 'UTF-8') - 1);
                $stem = mb_substr($name, 0, -mb_strlen($extension, 'UTF-8') - 1, 'UTF-8');
                $trimmedStem = trim(mb_substr($stem, 0, $stemLength, 'UTF-8'));

                $name = ($trimmedStem === '' || trim($trimmedStem, '.') === '')
                    ? $fallback.'.'.$extension
                    : $trimmedStem.'.'.$extension;
            } else {
                $name = trim(mb_substr($name, 0, $maxLength, 'UTF-8'));
            }
        }

        // A name made of nothing but dots is still a path: a company called
        // '..' would put every entry of its archive one directory above
        // wherever the reader unzipped it.
        if ($name === '' || trim($name, '.') === '') {
            return $fallback;
        }

        return $name;
    }

    /**
     * Two invoices may genuinely be called invoice.pdf; inside one archive
     * they cannot, and a silently dropped entry is worse than a suffix.
     *
     * @param  array<string, true>  $used
     */
    private function unique(string $name, array &$used): string
    {
        $candidate = $name;
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : mb_substr($name, 0, -mb_strlen($extension) - 1);
        $suffix = 1;

        while (isset($used[mb_strtolower($candidate)])) {
            $suffix++;
            $candidate = $extension === ''
                ? "{$stem} ({$suffix})"
                : "{$stem} ({$suffix}).{$extension}";
        }

        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }
}
