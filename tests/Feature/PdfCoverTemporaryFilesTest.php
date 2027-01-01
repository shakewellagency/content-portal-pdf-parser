<?php

use Illuminate\Support\Facades\Storage;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes\GetS3ParserFileTempAction;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PDFPageParsers\CoverPhotoAction;

it('preserves complete temporary PDF bytes for extension and MIME file types', function (string $fileType) {
    Storage::fake('local');
    $contents = '%PDF-synthetic-fixture';
    Storage::disk('local')->put('fixtures/input.pdf', $contents);
    $package = (object) ['file_path' => 'fixtures/input.pdf', 'file_type' => $fileType];
    $path = null;

    try {
        $path = (new GetS3ParserFileTempAction)->execute($package);

        expect(file_get_contents($path))->toBe($contents);
        expect(pathinfo($path, PATHINFO_EXTENSION))->toBe('pdf');
        expect(str_starts_with(basename($path), 'parser_file_'))->toBeTrue();
        expect(file_exists(substr($path, 0, -4)))->toBeFalse();
    } finally {
        if ($path !== null) {
            @unlink($path);
        }
    }
})->with(['pdf', 'application/pdf']);

it('can keep cover PDF temporary files outside the legacy parser sweep', function () {
    Storage::fake('local');
    Storage::disk('local')->put('fixtures/input.pdf', '%PDF-synthetic-fixture');
    $package = (object) ['file_path' => 'fixtures/input.pdf', 'file_type' => 'application/pdf'];
    $path = null;

    try {
        $path = (new GetS3ParserFileTempAction)->execute($package, 'cover_pdf_');

        expect(str_starts_with(basename($path), 'cover_pdf_'))->toBeTrue();
        expect(str_starts_with(basename($path), 'parser_'))->toBeFalse();
        expect(file_get_contents($path))->toBe('%PDF-synthetic-fixture');
    } finally {
        if ($path !== null) {
            @unlink($path);
        }
    }
});

it('does not fetch or render cover files for later pages', function () {
    Storage::shouldReceive('disk')->never();

    $result = (new CoverPhotoAction)->execute((object) ['page_no' => 2], (object) [], (object) []);

    expect($result)->toBeNull();
});
