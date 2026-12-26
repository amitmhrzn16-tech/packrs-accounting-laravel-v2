<?php

namespace App\Services\Vendors\NewVendor;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** The KYC of one vendor, as the DMS's own "Create KYC" form asks for it. */
final class Kyc
{
    public const DOCUMENTS = ['citizenship', 'national_id', 'passport', 'driving_license', 'voter_id'];

    /** Outside the public folder. Kept only until the DMS has it. */
    private const FOLDER = 'new-vendor-kyc';

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        $text = fn (int $max) => ['required', 'string', "max:{$max}"];

        return [
            'full_name' => $text(160), 'father_name' => $text(160), 'grandfather_name' => $text(160), 'gender' => ['required', 'in:male,female,other'],
            'nationality' => $text(80), 'occupation' => $text(120), 'address' => $text(255), 'current_address' => ['nullable', 'string', 'max:255'],
            'document_type' => ['required', 'in:'.implode(',', self::DOCUMENTS)], 'document_number' => ['nullable', 'string', 'max:100'],
            'pan' => ['nullable', 'string', 'max:40'],
            'document' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ];
    }

    public static function keep(UploadedFile $file, string $id): string
    {
        return (string) $file->storeAs(self::FOLDER, $id.'.'.$file->extension(), 'local');
    }

    public static function drop(?string $path): void
    {
        if ($path && str_starts_with($path, self::FOLDER.'/')) {
            Storage::disk('local')->delete($path);
        }
    }
}
