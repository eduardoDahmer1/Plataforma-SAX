<?php

namespace Tests\Unit;

use App\Services\ImageConverterService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Imagick;
use ImagickDraw;
use ImagickPixel;
use Tests\TestCase;

class ProfileImageConversionTest extends TestCase
{
    public function test_wide_photo_is_cropped_from_the_center_into_a_square_webp(): void
    {
        Storage::fake('public');

        $source = new Imagick();
        $source->newImage(900, 300, new ImagickPixel('#ff0000'), 'png');
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('#00ff00'));
        $draw->rectangle(300, 0, 599, 299);
        $draw->setFillColor(new ImagickPixel('#0000ff'));
        $draw->rectangle(600, 0, 899, 299);
        $source->drawImage($draw);

        $file = UploadedFile::fake()->createWithContent('wide.png', $source->getImageBlob());
        $source->clear();

        $path = app(ImageConverterService::class)->toWebp($file, 'profile-photos', [
            'width' => 640,
            'height' => 640,
            'fit' => 'cover',
            'filename' => 'avatar',
        ]);

        Storage::disk('public')->assertExists($path);
        $contents = Storage::disk('public')->get($path);
        $this->assertSame([640, 640], array_slice(getimagesizefromstring($contents), 0, 2));

        $result = new Imagick();
        $result->readImageBlob($contents);
        $center = $result->getImagePixelColor(320, 320)->getColor();
        $result->clear();

        $this->assertGreaterThan(180, $center['g']);
        $this->assertLessThan(60, $center['r']);
        $this->assertLessThan(60, $center['b']);
    }
}
