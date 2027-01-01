<?php

namespace Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Exceptions\FilePathNotFoundException;

class GetS3ParserFileTempAction
{
    /**
     * Copy the package PDF from S3 to a local file and return its path.
     * With $directory, the file is written there as input.pdf (the caller removes it);
     * otherwise a parser_file_* file in the temp directory, as before.
     */
    public function execute($package, ?string $directory = null)
    {

        $fileContent = Storage::disk(config('shakewell-parser.s3'))->get($package->file_path);

        if (! $fileContent) {
            LoggerInfo("package:$package->id - PDF does not exist on S3.", [
                'package' => $package->toArray(),
            ]);
            throw new FilePathNotFoundException('PDF does not exist on S3');
        }

        if ($directory !== null) {
            $parserFile = $directory.'/input.pdf';
        } else {
            $currentTimestamp = now()->timestamp;
            $tempPath = tempnam(sys_get_temp_dir(), "parser_file_{$package->hash}_{$currentTimestamp}_");
            // Always .pdf: file_type can be a MIME type such as application/pdf,
            // which would put a slash in the file name.
            $parserFile = $tempPath.'.pdf';
            rename($tempPath, $parserFile);
        }

        if (@file_put_contents($parserFile, $fileContent) !== strlen($fileContent)) {
            @unlink($parserFile);
            throw new RuntimeException('Unable to write the complete PDF to a temporary file.');
        }

        return $parserFile;
    }
}
