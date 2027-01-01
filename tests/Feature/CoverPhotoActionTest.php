<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes\GetS3ParserFileTempAction;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PDFPageParsers\CoverPhotoAction;

const ONE_PAGE_PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 100 100]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

function coverFolders(): array
{
    return glob(sys_get_temp_dir().'/cover_*', GLOB_ONLYDIR) ?: [];
}

function coverRendition(): object
{
    return new class
    {
        public $cover_photo_path = null;

        public bool $saved = false;

        public function save(): void
        {
            $this->saved = true;
        }
    };
}

function coverPackage(string $path): object
{
    return (object) ['id' => 'package-1', 'file_path' => $path, 'file_type' => 'application/pdf', 'hash' => 'abc123'];
}

it('writes the whole PDF to a .pdf temp file for extension and MIME file types', function (string $fileType) {
    Storage::fake('local');
    Storage::disk('local')->put('fixtures/input.pdf', ONE_PAGE_PDF);
    $package = (object) ['file_path' => 'fixtures/input.pdf', 'file_type' => $fileType, 'hash' => 'abc123'];

    $path = (new GetS3ParserFileTempAction)->execute($package);

    try {
        expect(pathinfo($path, PATHINFO_EXTENSION))->toBe('pdf')
            ->and(str_starts_with(basename($path), 'parser_file_abc123_'))->toBeTrue()
            ->and(file_get_contents($path))->toBe(ONE_PAGE_PDF)
            ->and(file_exists(substr($path, 0, -4)))->toBeFalse();
    } finally {
        @unlink($path);
    }
})->with(['pdf', 'application/pdf']);

it('writes the PDF as input.pdf in a given folder', function () {
    Storage::fake('local');
    Storage::disk('local')->put('fixtures/input.pdf', ONE_PAGE_PDF);
    $directory = sys_get_temp_dir().'/cover_test_'.bin2hex(random_bytes(4));
    mkdir($directory, 0700);

    try {
        $path = (new GetS3ParserFileTempAction)->execute(coverPackage('fixtures/input.pdf'), $directory);

        expect($path)->toBe($directory.'/input.pdf')
            ->and(file_get_contents($path))->toBe(ONE_PAGE_PDF);
    } finally {
        @unlink($directory.'/input.pdf');
        @rmdir($directory);
    }
});

it('does nothing for pages after the first', function () {
    Storage::shouldReceive('disk')->never();

    expect((new CoverPhotoAction)->execute((object) ['page_no' => 2], coverRendition(), coverPackage('x')))->toBeNull();
});

it('renders and stores the cover, then removes its temp folder', function () {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is not installed.');
    }
    Storage::fake('local');
    Storage::disk('local')->put('fixtures/input.pdf', ONE_PAGE_PDF);
    $before = coverFolders();
    $rendition = coverRendition();

    (new CoverPhotoAction)->execute((object) ['page_no' => 1], $rendition, coverPackage('fixtures/input.pdf'));

    expect($rendition->saved)->toBeTrue()
        ->and($rendition->cover_photo_path)->toBe('abc123/assets/cover-photo.png')
        ->and(Storage::disk('local')->size('abc123/assets/cover-photo.png'))->toBeGreaterThan(0)
        ->and(coverFolders())->toBe($before);
});

it('logs diagnostics and rethrows when ImageMagick cannot read the file', function () {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is not installed.');
    }
    Storage::fake('local');
    Storage::disk('local')->put('fixtures/input.pdf', 'not a pdf');
    Log::spy();
    $before = coverFolders();
    $rendition = coverRendition();

    expect(fn () => (new CoverPhotoAction)->execute((object) ['page_no' => 1], $rendition, coverPackage('fixtures/input.pdf')))
        ->toThrow(ImagickException::class);

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        return $message === 'PDF cover image read failed.'
            && $context['package_id'] === 'package-1'
            && $context['file_size'] === 9
            && $context['has_pdf_signature'] === false
            && is_array($context['imagemagick_pdf_formats'])
            && is_string($context['imagemagick_version']);
    });
    expect($rendition->saved)->toBeFalse()
        ->and(coverFolders())->toBe($before);
});

it('does not save a cover path when storage fails, and removes its temp folder', function () {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is not installed.');
    }
    $disk = Mockery::mock();
    $disk->shouldReceive('get')->andReturn(ONE_PAGE_PDF);
    $disk->shouldReceive('put')->andReturnFalse();
    Storage::shouldReceive('disk')->andReturn($disk);
    $before = coverFolders();
    $rendition = coverRendition();

    expect(fn () => (new CoverPhotoAction)->execute((object) ['page_no' => 1], $rendition, coverPackage('fixtures/input.pdf')))
        ->toThrow(RuntimeException::class, 'Unable to store the cover image.');

    expect($rendition->saved)->toBeFalse()
        ->and($rendition->cover_photo_path)->toBeNull()
        ->and(coverFolders())->toBe($before);
});
