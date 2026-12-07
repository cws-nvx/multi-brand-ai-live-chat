<?php

/*
| Phase 6 (P6-04): every upload is checked by its REAL type and re-saved as a
| clean copy - GPS / phone data and hidden extra content are gone.
*/

use App\Receipts\ImageCleaner;

function jpegOf(int $w = 300, int $h = 200): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 240, 240, 240));
    ob_start();
    imagejpeg($img, null, 90);

    return (string) ob_get_clean();
}

/** A JPEG with an EXIF block (like a phone photo) carrying a GPS position. */
function jpegWithGps(): string
{
    $jpeg = jpegOf();
    $exif = "Exif\0\0".'GPSLatitude=3.139003N;GPSLongitude=101.686855E;Model=SecretPhone X';
    $app1 = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;

    return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
}

it('accepts JPEG, PNG and WebP by their real bytes and always returns a clean JPEG', function (string $type) {
    $img = imagecreatetruecolor(120, 80);
    ob_start();
    match ($type) {
        'jpeg' => imagejpeg($img),
        'png' => imagepng($img),
        'webp' => imagewebp($img),
    };
    $clean = ImageCleaner::clean((string) ob_get_clean());

    expect($clean['source_type'])->toBe($type)
        ->and(ImageCleaner::signature($clean['bytes']))->toBe('jpeg')
        ->and([$clean['width'], $clean['height']])->toBe([120, 80])
        ->and($clean['sha256'])->toBe(hash('sha256', $clean['bytes']));
})->with(['jpeg', 'png', 'webp']);

it('removes the GPS position and phone data hidden in a photo', function () {
    $original = jpegWithGps();
    expect($original)->toContain('GPSLatitude');

    $clean = ImageCleaner::clean($original)['bytes'];

    expect($clean)->not->toContain('GPSLatitude')->not->toContain('SecretPhone')->not->toContain("Exif\0\0");
});

it('drops anything hidden after the image data', function () {
    $clean = ImageCleaner::clean(jpegOf()."HIDDEN-PAYLOAD<?php system('x'); ?>")['bytes'];

    expect($clean)->not->toContain('HIDDEN-PAYLOAD')->not->toContain('<?php');
});

it('refuses files that are not really images, whatever their name', function (string $bytes) {
    expect(fn () => ImageCleaner::clean($bytes))->toThrow(InvalidArgumentException::class);
})->with([
    'PDF' => "%PDF-1.7\n1 0 obj",
    'Windows program' => "MZ\x90\x00\x03\x00\x00\x00",
    'HTML' => '<html><script>alert(1)</script></html>',
    'empty' => '',
    'JPEG signature with garbage' => "\xFF\xD8\xFF".str_repeat('x', 200),
]);

it('refuses an image bomb before decoding it (header says 30,000 x 30,000 pixels)', function () {
    // A minimal PNG header (IHDR) that claims a huge image.
    $ihdr = pack('NNCCCCC', 30000, 30000, 8, 2, 0, 0, 0);
    $png = "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));

    expect(fn () => ImageCleaner::clean($png))->toThrow(InvalidArgumentException::class, 'too large');
});

it('refuses more than 5 MB and shrinks very large photos to 2000 px', function () {
    expect(fn () => ImageCleaner::clean(str_repeat('x', ImageCleaner::MAX_BYTES + 1)))->toThrow(InvalidArgumentException::class, '5 MB');

    $clean = ImageCleaner::clean(jpegOf(3000, 1500));
    expect([$clean['width'], $clean['height']])->toBe([2000, 1000]);
});
