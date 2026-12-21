<?php

namespace Tests\Unit;

use App\Support\ImageOrientation;
use PHPUnit\Framework\TestCase;

/**
 * A phone photo held upright is stored sideways with an EXIF note. The browser
 * honours the note; the sealer must too, or the marks land on the wrong part
 * of the picture.
 */
class ImageOrientationTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    /** A 40×20 JPEG carrying the given EXIF orientation, in either byte order. */
    private function jpeg(int $orientation, bool $bigEndian = true): string
    {
        $img = imagecreatetruecolor(40, 20);
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();

        $s = $bigEndian ? 'n' : 'v';
        $l = $bigEndian ? 'N' : 'V';
        $tiff = ($bigEndian ? 'MM' : 'II') . pack($s, 42) . pack($l, 8)
            . pack($s, 1)                                               // one entry
            . pack($s, 0x0112) . pack($s, 3) . pack($l, 1) . pack($s, $orientation) . "\0\0"
            . pack($l, 0);                                              // no next IFD

        $app1 = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;

        $path = tempnam(sys_get_temp_dir(), 'exif') . '.jpg';
        file_put_contents($path, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));
        $this->files[] = $path;

        return $path;
    }

    public function test_it_reads_the_tag_in_both_byte_orders(): void
    {
        $this->assertSame(6, ImageOrientation::read($this->jpeg(6, true)));
        $this->assertSame(8, ImageOrientation::read($this->jpeg(8, false)));
    }

    public function test_a_file_without_the_tag_is_upright(): void
    {
        $img = imagecreatetruecolor(10, 10);
        $path = tempnam(sys_get_temp_dir(), 'plain');
        imagepng($img, $path);
        $this->files[] = $path;

        $this->assertSame(1, ImageOrientation::read($path));

        $scratch = [];
        $this->assertSame($path, ImageOrientation::upright($path, $scratch));
        $this->assertSame([], $scratch);
    }

    public function test_a_quarter_turned_photo_comes_out_upright(): void
    {
        $scratch = [];
        $out = ImageOrientation::upright($this->jpeg(6), $scratch);
        $this->files = array_merge($this->files, $scratch);

        [$w, $h] = getimagesize($out);
        $this->assertSame([20, 40], [$w, $h]);
        $this->assertContains($out, $scratch);
    }

    public function test_a_half_turned_photo_keeps_its_shape(): void
    {
        $scratch = [];
        $out = ImageOrientation::upright($this->jpeg(3), $scratch);
        $this->files = array_merge($this->files, $scratch);

        $this->assertSame([40, 20], array_slice(getimagesize($out), 0, 2));
    }
}
