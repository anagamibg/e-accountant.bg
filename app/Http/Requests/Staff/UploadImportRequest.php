<?php

namespace App\Http\Requests\Staff;

use App\Support\Period;
use Illuminate\Foundation\Http\FormRequest;

class UploadImportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxFiles = (int) config('accounting.upload.max_files', 3);
        $maxSize = (int) config('accounting.upload.max_size_kb', 20480);
        $extensions = config('accounting.upload.extensions', ['xls', 'xlsx', 'csv']);

        return [
            'files' => ['required', 'array', 'min:1', 'max:'.$maxFiles],
            'files.*' => ['required', 'file', 'max:'.$maxSize, 'mimes:'.implode(',', $extensions)],
            'year' => ['required', 'integer', 'min:2000', 'max:'.Period::latestSelectableYear()],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'notify' => ['boolean'],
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
        ];
    }
}
