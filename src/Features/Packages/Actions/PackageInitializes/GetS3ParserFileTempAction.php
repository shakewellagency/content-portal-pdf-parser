<?php

namespace Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes;

use Illuminate\Support\Facades\Storage;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Exceptions\FilePathNotFoundException;

class GetS3ParserFileTempAction
{
    public function execute($package, string $prefix = 'parser_file_')
    {
        
        $fileContent = Storage::disk(config('shakewell-parser.s3'))->get($package->file_path);
        
        if (!$fileContent) {
            LoggerInfo("package:$package->id - PDF does not exist on S3.", [
                'package' => $package->toArray(),
            ]);
            throw new FilePathNotFoundException('PDF does not exist on S3');
        }

        $tempPath = @tempnam(sys_get_temp_dir(), $prefix);
        if ($tempPath === false) {
            throw new \RuntimeException('Unable to create temporary PDF file.');
        }

        $parserFile = $tempPath . '.pdf';
        $renamed = false;
        $complete = false;

        try {
            $renamed = @rename($tempPath, $parserFile);
            if (!$renamed) {
                throw new \RuntimeException('Unable to prepare temporary PDF file.');
            }

            if (@file_put_contents($parserFile, $fileContent) !== strlen($fileContent)) {
                throw new \RuntimeException('Unable to write complete temporary PDF file.');
            }

            $complete = true;

            return $parserFile;
        } finally {
            if (!$complete) {
                @unlink($renamed ? $parserFile : $tempPath);
            }
        }
    }
}
