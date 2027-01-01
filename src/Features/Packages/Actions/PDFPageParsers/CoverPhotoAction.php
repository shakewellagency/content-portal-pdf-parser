<?php

namespace Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PDFPageParsers;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes\GetS3ParserFileTempAction;
use Imagick;
use Symfony\Component\Process\ExecutableFinder;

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

        $parserFile = (new GetS3ParserFileTempAction)->execute($package, 'cover_pdf_');
        $tempImagePath = null;
        $imagePath = null;

        try {
            $tempImagePath = @tempnam(sys_get_temp_dir(), 'image_');
            if ($tempImagePath === false) {
                throw new \RuntimeException('Unable to create temporary cover image.');
            }

            $targetImagePath = $tempImagePath . '.jpg';
            if (!@rename($tempImagePath, $targetImagePath)) {
                throw new \RuntimeException('Unable to prepare temporary cover image.');
            }
            $imagePath = $targetImagePath;
            $tempImagePath = null;

            $imagick = new Imagick();
            $imagick->setResolution(300, 300); // Set resolution for high-quality output
            try {
                if ($imagick->readImage($parserFile.'[0]') === false) {
                    throw new \ImagickException('Unable to read PDF cover image.');
                }
            } catch (\ImagickException $exception) {
                try {
                    Log::warning('PDF cover image read failed.', [
                        'has_pdf_signature' => @file_get_contents($parserFile, false, null, 0, 5) === '%PDF-',
                        'ghostscript_executable_available' => (new ExecutableFinder)->find('gs') !== null,
                    ]);
                } catch (\Throwable) {
                    // Diagnostics must not replace the rendering failure.
                }

                throw $exception;
            }
            $imagick->setImageFormat('jpg');
            if ($imagick->writeImage($imagePath) === false) {
                throw new \RuntimeException('Unable to render cover image.');
            }

            $imagick->clear();
            $imagick->destroy();
            $s3FilePath = "{$package->hash}/assets/cover-photo.png";

            $imageContent = @file_get_contents($imagePath);
            if ($imageContent === false || $imageContent === '') {
                throw new \RuntimeException('Unable to read rendered cover image.');
            }

            if (Storage::disk(config('shakewell-parser.s3'))->put($s3FilePath, $imageContent) === false) {
                throw new \RuntimeException('Unable to store cover image.');
            }

            $rendition->cover_photo_path = $s3FilePath;
            $rendition->save();

            return $rendition;
        } finally {
            @unlink($parserFile);
            if (is_string($tempImagePath)) {
                @unlink($tempImagePath);
            }
            if ($imagePath !== null) {
                @unlink($imagePath);
            }
        }
    }
}
