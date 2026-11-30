<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class ProfilePhotoService
{
    public function replace(User $user, UploadedFile $photo): void
    {
        $oldPath = $user->profile_photo_path;
        $newPath = app(ImageConverterService::class)->toWebp(
            $photo,
            'profile-photos',
            [
                'quality' => 82,
                'width' => 640,
                'height' => 640,
                'fit' => 'cover',
                'filename' => 'user-'.$user->getKey().'-avatar-'.now()->format('YmdHis').'-'.bin2hex(random_bytes(3)),
            ]
        );

        $user->forceFill(['profile_photo_path' => $newPath])->save();

        if ($oldPath && $oldPath !== $newPath && str_starts_with($oldPath, 'profile-photos/')) {
            Storage::disk('public')->delete($oldPath);
        }
    }

    public function remove(User $user): void
    {
        $oldPath = $user->profile_photo_path;
        $user->forceFill(['profile_photo_path' => null])->save();

        if ($oldPath && str_starts_with($oldPath, 'profile-photos/')) {
            Storage::disk('public')->delete($oldPath);
        }
    }
}
