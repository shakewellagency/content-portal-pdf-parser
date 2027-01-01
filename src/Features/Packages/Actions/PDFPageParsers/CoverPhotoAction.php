<?php

namespace Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PDFPageParsers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Imagick;
use ImagickException;
use RuntimeException;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes\GetS3ParserFileTempAction;
use Throwable;

class CoverPhotoAction
{
    public function execute(
        $renditionPage,
        $rendition,
        $package
    ) {

        if ($renditionPage->page_no !== 1) {
            return;
        }

        // A private folder per run. Its name must not start with "parser_":
        // UnlinkTempFileAction deletes every parser_* entry in the temp directory.
        $directory = sys_get_temp_dir().'/cover_'.bin2hex(random_bytes(8));
        if (! @mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create a temporary folder for the cover image.');
        }

        try {
            $parserFile = (new GetS3ParserFileTempAction)->execute($package, $directory);
            $imagePath = $directory.'/cover.jpg';

            $imagick = new Imagick;
            $imagick->setResolution(300, 300); // Set resolution for high-quality output
            try {
                $imagick->readImage($parserFile.'[0]'); // Read the first page of the PDF
            } catch (ImagickException $exception) {
                $this->logReadFailure($package, $parserFile, $exception);

                throw $exception;
            }
            $imagick->setImageFormat('jpg');
            $imagick->writeImage($imagePath);
            $imagick->clear();
            $imagick->destroy();

            $imageContent = @file_get_contents($imagePath);
            if ($imageContent === false || $imageContent === '') {
                throw new RuntimeException('Unable to read the rendered cover image.');
            }

            $s3FilePath = "{$package->hash}/assets/cover-photo.png";
            if (Storage::disk(config('shakewell-parser.s3'))->put($s3FilePath, $imageContent) === false) {
                throw new RuntimeException('Unable to store the cover image.');
            }

            $rendition->cover_photo_path = $s3FilePath;
            $rendition->save();

            return $rendition;
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    /**
     * Record what the runtime knows when ImageMagick cannot read the PDF, so the
     * next failure says whether the file or the ImageMagick build is at fault.
     * "No decode delegate" means ImageMagick has no PDF coder; ImageMagick on the
     * Vapor image uses the Ghostscript library, so the gs program is not checked.
     */
    private function logReadFailure($package, string $parserFile, ImagickException $exception): void
    {
        try {
            $header = @file_get_contents($parserFile, false, null, 0, 1024);

            Log::warning('PDF cover image read failed.', [
                'package_id' => $package->id ?? null,
                'imagick_message' => $exception->getMessage(),
                'file_size' => @filesize($parserFile),
                'has_pdf_signature' => is_string($header) && str_contains($header, '%PDF-'),
                'imagemagick_pdf_formats' => Imagick::queryFormats('PDF'),
                'imagemagick_version' => Imagick::getVersion()['versionString'] ?? null,
            ]);
        } catch (Throwable) {
            // The diagnostics must never replace the original failure.
        }
    }
}
