<?php

namespace Tests\Unit\AttendanceApp;

use App\Exceptions\AttendanceAppException;
use App\Services\AttendanceApp\CaptureStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CaptureStorageServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config()->set('attendance_app.photo.disk', 'local');
    }

    public function test_normalizes_valid_png_into_private_resized_jpeg(): void
    {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 80, 120, 180));
        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($img);

        $file = UploadedFile::fake()->createWithContent('selfie.png', $pngBytes);
        $stored = app(CaptureStorageService::class)->storeNormalized($file);

        $this->assertSame('local', $stored['disk']);
        $this->assertSame('image/jpeg', $stored['mime']);
        $this->assertSame(720, $stored['width']);
        $this->assertSame(480, $stored['height']);
        $this->assertSame(64, strlen($stored['sha256']));
        Storage::disk('local')->assertExists($stored['storage_key']);
    }

    public function test_rejects_oversize_upload_with_413(): void
    {
        config()->set('attendance_app.photo.max_upload_kb', 256);

        $oversize = UploadedFile::fake()->createWithContent('big.jpg', str_repeat('A', 300 * 1024));

        try {
            app(CaptureStorageService::class)->storeNormalized($oversize);
            $this->fail('Expected PHOTO_TOO_LARGE');
        } catch (AttendanceAppException $e) {
            $this->assertSame('PHOTO_TOO_LARGE', $e->errorCode);
            $this->assertSame(413, $e->status);
        }
    }

    public function test_rejects_huge_dimension_image_before_decoding_with_422(): void
    {
        config()->set('attendance_app.photo.max_dimension_px', 512);

        $img = imagecreatetruecolor(600, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 200, 200));
        ob_start();
        imagejpeg($img, null, 70);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $file = UploadedFile::fake()->createWithContent('huge.jpg', $bytes);

        try {
            app(CaptureStorageService::class)->storeNormalized($file);
            $this->fail('Expected PHOTO_INVALID for oversized dimensions');
        } catch (AttendanceAppException $e) {
            $this->assertSame('PHOTO_INVALID', $e->errorCode);
            $this->assertSame(422, $e->status);
        }
    }

    public function test_rejects_html_and_php_files_disguised_as_jpeg(): void
    {
        $fake = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo "pwn"; ?>');

        try {
            app(CaptureStorageService::class)->storeNormalized($fake);
            $this->fail('Expected PHOTO_TYPE_UNSUPPORTED');
        } catch (AttendanceAppException $e) {
            $this->assertSame('PHOTO_TYPE_UNSUPPORTED', $e->errorCode);
            $this->assertSame(415, $e->status);
        }
    }
}
