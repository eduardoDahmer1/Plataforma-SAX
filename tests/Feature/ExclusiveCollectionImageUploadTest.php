<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExclusiveCollectionImageUploadTest extends TestCase
{
    public function test_banner_upload_keeps_the_full_frame_without_adding_padding(): void
    {
        $this->withoutMiddleware();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('banner9')->nullable();
            $table->string('banner9_link')->nullable();
        });
        DB::table('attributes')->insert(['id' => 1, 'banner9_link' => '/categorias-filhas/carteras']);
        Storage::fake('public');
        // Prevent the upload's cache cleanup from touching the stage's route/config files.
        Artisan::shouldReceive('call')->andReturn(0);

        foreach ([[2400, 1350, 2000, 1125], [1350, 2400, 1125, 2000], [1200, 675, 1200, 675]] as [$width, $height, $expectedWidth, $expectedHeight]) {
            $source = new \Imagick();
            $source->newImage($width, $height, new \ImagickPixel('#00bb00'), 'png');
            $draw = new \ImagickDraw();
            $draw->setFillColor('#ee0000');
            $draw->rectangle(0, 0, $width / 3, $height - 1);
            $draw->setFillColor('#0000ee');
            $draw->rectangle($width * 2 / 3, 0, $width - 1, $height - 1);
            $source->drawImage($draw);
            $file = UploadedFile::fake()->createWithContent('horizontal.png', $source->getImageBlob());
            $source->clear();

            $this->postJson(route('admin.banner9.upload'), ['banner9' => $file])
                ->assertOk()->assertJsonPath('success', true);

            $contents = Storage::disk('public')->get('uploads/banner9.webp');
            $this->assertSame([$expectedWidth, $expectedHeight, IMAGETYPE_WEBP], array_slice(getimagesizefromstring($contents), 0, 3));
            $result = new \Imagick();
            $result->readImageBlob($contents);
            // Edge markers verify that neither side was cropped and neither row padded.
            foreach ([1, $expectedHeight - 2] as $y) {
                foreach ([[1, 'r'], [(int) ($expectedWidth / 2), 'g'], [$expectedWidth - 2, 'b']] as [$x, $channel]) {
                    $color = $result->getImagePixelColor($x, $y)->getColor();
                    $this->assertGreaterThan(150, $color[$channel]);
                    foreach (array_diff(['r', 'g', 'b'], [$channel]) as $other) {
                        $this->assertLessThan(50, $color[$other]);
                    }
                }
            }
            $result->clear();
        }
        $this->assertDatabaseHas('attributes', [
            'id' => 1, 'banner9' => 'banner9.webp', 'banner9_link' => '/categorias-filhas/carteras',
        ]);
    }
}
