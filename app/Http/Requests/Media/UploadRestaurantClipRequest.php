<?php

declare(strict_types=1);

namespace App\Http\Requests\Media;

use Illuminate\Foundation\Http\FormRequest;

final class UploadRestaurantClipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $maxKilobytes = (int) config('media.limits.public_video_kb', 51200);

        return [
            'file' => [
                'required',
                'file',
                // Not 'image': this is video. mimes + mimetypes both, because
                // mimes checks the extension and mimetypes checks the sniffed type.
                'mimes:mp4,mov',
                'mimetypes:video/mp4,video/quicktime',
                'max:'.$maxKilobytes,
            ],
        ];
    }
}
