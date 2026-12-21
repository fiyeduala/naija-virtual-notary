<?php

namespace App\Support;

/**
 * Phone photos are saved sideways, with a note saying which way is up.
 *
 * A camera writes the sensor's pixels as they came and records the way the
 * phone was held in the JPEG's EXIF "Orientation" tag. Every browser reads
 * that tag, so the notary's editor shows the photo upright, and the notary
 * places their marks on the upright picture. TCPDF does not read it. It
 * would draw the raw pixels, which are sideways, and the marks would land on
 * the wrong parts of the page. So before a photo is sealed it is turned
 * upright here, the same way the browser turned it.
 *
 * The tag is read with a small parser of our own, not exif_read_data(),
 * because the exif extension is not on every PHP build and this one tag is
 * all that matters. The turning is done with GD. Without GD the original
 * file is used as it is, which is what happened before this class existed.
 */
class ImageOrientation
{
    /**
     * The EXIF orientation of a JPEG: 1 (already upright) to 8. Anything
     * that is not a JPEG, has no tag, or cannot be read counts as 1.
     */
    public static function read(string $path): int
    {
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return 1;
        }

        try {
            if (fread($fh, 2) !== "\xFF\xD8") {
                return 1; // not a JPEG
            }

            // Walk the segments up to the image data. EXIF is in APP1 and
            // sits near the start, so this reads a few hundred bytes.
            while (! feof($fh)) {
                $marker = fread($fh, 2);
                if (strlen($marker) < 2 || $marker[0] !== "\xFF") {
                    return 1;
                }

                $code = ord($marker[1]);
                if ($code === 0xDA || $code === 0xD9) {
                    return 1; // image data or end: no EXIF before it
                }

                $len = unpack('n', (string) fread($fh, 2))[1] ?? 0;
                if ($len < 2) {
                    return 1;
                }

                if ($code !== 0xE1) {
                    fseek($fh, $len - 2, SEEK_CUR);
                    continue;
                }

                $segment = (string) fread($fh, $len - 2);
                if (strncmp($segment, "Exif\0\0", 6) !== 0) {
                    continue; // an XMP APP1; EXIF may still follow
                }

                return self::fromTiff(substr($segment, 6));
            }

            return 1;
        } finally {
            fclose($fh);
        }
    }

    /** Find tag 0x0112 in the first IFD of a TIFF block. */
    private static function fromTiff(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }

        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }

        $short = $order === 'II' ? 'v' : 'n';
        $long  = $order === 'II' ? 'V' : 'N';

        $ifd = unpack($long, substr($tiff, 4, 4))[1];
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }

        $count = unpack($short, substr($tiff, $ifd, 2))[1];

        for ($i = 0; $i < $count; $i++) {
            $at = $ifd + 2 + $i * 12;
            if ($at + 12 > strlen($tiff)) {
                return 1;
            }

            if (unpack($short, substr($tiff, $at, 2))[1] === 0x0112) {
                // A SHORT value sits in the first two bytes of the value field.
                $value = unpack($short, substr($tiff, $at + 8, 2))[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /**
     * A path to an upright copy of the image, or the original path when it
     * already is upright or cannot be turned.
     *
     * A copy that was made is added to $scratch, for the caller to delete.
     */
    public static function upright(string $path, array &$scratch): string
    {
        $orientation = self::read($path);

        if ($orientation === 1 || ! function_exists('imagecreatefromjpeg')) {
            return $path;
        }

        $img = @imagecreatefromjpeg($path);
        if (! $img) {
            return $path;
        }

        // imagerotate() turns anticlockwise, so -90 is a quarter turn clockwise.
        // 5 and 7 are mirror images of 6 and 8.
        $steps = match ($orientation) {
            2 => [['flip', IMG_FLIP_HORIZONTAL]],
            3 => [['rotate', 180]],
            4 => [['flip', IMG_FLIP_VERTICAL]],
            5 => [['rotate', -90], ['flip', IMG_FLIP_HORIZONTAL]],
            6 => [['rotate', -90]],
            7 => [['rotate', -90], ['flip', IMG_FLIP_VERTICAL]],
            8 => [['rotate', 90]],
            default => [],
        };

        foreach ($steps as [$op, $arg]) {
            if ($op === 'flip') {
                imageflip($img, $arg);
            } else {
                $turned = imagerotate($img, $arg, 0);
                if (! $turned) {

                    return $path;
                }
                $img = $turned;
            }
        }

        // tempnam() creates the bare name as an empty file; it goes on the
        // scratch list too, or every sealed photo leaves one behind.
        $base = tempnam(sys_get_temp_dir(), 'nvn_upright_');
        $out  = $base . '.jpg';
        $scratch[] = $base;

        $ok = imagejpeg($img, $out, 92);

        if (! $ok) {
            @unlink($out);

            return $path;
        }

        $scratch[] = $out;

        return $out;
    }
}
