<?php

namespace App\Http\Requests\Client;

use App\Enums\DocumentType;
use App\Support\Period;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The customer's upload form: files, what they are, and which month for.
 */
class UploadDocumentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxFiles = (int) config('accounting.documents.max_files', 15);
        $maxSize = (int) config('accounting.documents.max_size_kb', 20480);
        /** @var array<int, string> $extensions */
        $extensions = config('accounting.documents.extensions', ['pdf']);

        return [
            'files' => ['required', 'array', 'min:1', 'max:'.$maxFiles],
            // Checked by extension rather than by content: nothing here is
            // ever opened or parsed, and a scanner that writes an unusual
            // JPEG should not be the reason a customer cannot file it.
            'files.*' => ['required', 'file', 'max:'.$maxSize, 'extensions:'.implode(',', $extensions)],
            'type' => ['required', Rule::enum(DocumentType::class)],
            'year' => ['required', 'integer', 'min:2000', 'max:'.Period::latestSelectableYear()],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'note' => ['nullable', 'string', 'max:2000'],
            // What the browser says it sent, so a batch PHP truncated can be
            // recognised; see after().
            'file_count' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * PHP drops everything past max_file_uploads out of $_FILES before any of
     * this runs, so a batch over that limit arrives short and passes every
     * rule above. Without this the customer is told their fifteen invoices
     * were filed and ten of them were.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $files = $this->file('files', []);

                if (! is_array($files)) {
                    return;
                }

                $sent = (int) $this->input('file_count');
                $arrived = count($files);

                if ($arrived > 0 && $arrived < $sent) {
                    $validator->errors()->add('files', __('documents.upload_truncated', [
                        'sent' => $sent,
                        'received' => $arrived,
                    ]));
                }

                // Enforced server-side as well as in the browser: the client UI
                // check can be bypassed with a direct multipart POST up to PHP's
                // post_max_size.
                $maxTotalKb = (int) config('accounting.documents.max_total_kb', 51200);
                $totalBytes = 0;

                foreach (Arr::flatten($files) as $file) {
                    if ($file instanceof UploadedFile) {
                        $totalBytes += max(0, (int) $file->getSize());
                    }
                }

                if ($maxTotalKb > 0 && $totalBytes > $maxTotalKb * 1024) {
                    $validator->errors()->add('files', __('documents.too_large', [
                        'size' => Number::fileSize($maxTotalKb * 1024, maxPrecision: 1),
                    ]));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'files' => __('common.upload'),
            'files.*' => __('common.upload'),
            'file_count' => __('common.upload'),
            'type' => __('documents.type'),
            'note' => __('documents.note'),
        ];
    }
}
