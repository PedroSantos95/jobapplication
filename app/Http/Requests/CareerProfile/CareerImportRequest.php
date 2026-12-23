<?php

namespace App\Http\Requests\CareerProfile;

use App\Enums\AiProvider;
use App\Models\CareerImport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A CV as a file or as pasted text. CvFile checks what the file really is.
 */
class CareerImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('create', CareerImport::class);

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'cv' => ['required_without:text', 'nullable', 'file', 'max:'.self::maxKilobytes()],
            'text' => ['required_without:cv', 'nullable', 'string', 'min:50', 'max:'.config('career_import.max_characters')],
            'ai' => ['nullable', Rule::enum(AiProvider::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $tooBig = __('career_import.too_big', ['size' => self::maxMegabytes()]);

        return [
            'cv.required_without' => __('career_import.choose'),
            'text.required_without' => __('career_import.choose'),
            // PHP refuses it before the rule above when its own limit is lower.
            'cv.uploaded' => $tooBig,
            'cv.max' => $tooBig,
            'text.min' => __('career_import.text_too_short'),
            'text.max' => __('career_import.unreadable.too_long'),
        ];
    }

    public static function maxMegabytes(): string
    {
        return rtrim(rtrim(number_format(self::maxKilobytes() / 1024, 1, ',', ''), '0'), ',');
    }

    public static function maxKilobytes(): int
    {
        return min((int) config('career_import.max_kilobytes'), intdiv((int) UploadedFile::getMaxFilesize(), 1024));
    }
}
