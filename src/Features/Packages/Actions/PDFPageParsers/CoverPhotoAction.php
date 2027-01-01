<?php

namespace Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PDFPageParsers;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes\GetS3ParserFileTempAction;
use Imagick;
use Symfony\Component\Process\ExecutableFinder;

class CoverPhotoAction
{
    private const TEMP_DIRECTORY = 'content-portal-cover-v1';
    private const STALE_AFTER_SECONDS = 10800; // Longer than InitialPageParserJob's 7200-second timeout.
    private const CLEANUP_SCAN_LIMIT = 100;

    public function execute(
        $renditionPage, 
        $rendition, 
        $package
    ) {

        if ($renditionPage->page_no !== 1) {
            return;
        }

        [$directory, $lease] = $this->createTemporaryWorkspace();

        try {
            $parserFile = (new GetS3ParserFileTempAction)->execute($package, 'cover_pdf_', $directory);
            $imagePath = $directory . '/cover.jpg';

            $imagick = new Imagick();
            $imagick->setResolution(300, 300); // Set resolution for high-quality output
            try {
                if ($imagick->readImage($parserFile.'[0]') === false) {
                    throw new \ImagickException('Unable to read PDF cover image.');
                }
            } catch (\ImagickException $exception) {
                try {
                    Log::warning('PDF cover image read failed.', [
                        'package_id' => is_string($package->id ?? null)
                            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $package->id)
                                ? $package->id : null,
                        'imagick_code' => (int) $exception->getCode(),
                        'has_pdf_signature' => str_contains(@file_get_contents($parserFile, false, null, 0, 1024) ?: '', '%PDF-'),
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
            try {
                $this->removeTemporaryWorkspace($directory, $lease);
            } catch (\Throwable) {
                // Leave interrupted cleanup for a later stale-workspace pass.
            } finally {
                fclose($lease);
            }
        }
    }

    private function createTemporaryWorkspace(): array
    {
        $root = $this->temporaryRoot();
        @mkdir($root, 0700);
        $rootStat = $this->privateDirectoryStat($root);
        if ($rootStat === false) {
            throw new \RuntimeException('Cover temporary storage is not private.');
        }

        $directory = $root . '/' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new \RuntimeException('Unable to create cover temporary workspace.');
        }
        $lease = @fopen($directory . '/.lock', 'x+b');
        if ($lease === false) {
            @rmdir($directory);
            throw new \RuntimeException('Unable to create cover temporary lease.');
        }

        $leaseStat = fstat($lease);
        $locked = flock($lease, LOCK_EX | LOCK_NB);
        if (!$locked
            || !$this->sameFile($leaseStat, @lstat($directory . '/.lock'))
            || $rootStat['uid'] !== $leaseStat['uid']
            || !$this->sameFile($rootStat, $this->privateDirectoryStat($root))) {
            if ($locked) {
                $this->removeTemporaryWorkspace($directory, $lease);
            }
            fclose($lease);
            throw new \RuntimeException('Unable to secure cover temporary workspace.');
        }

        try {
            $this->removeStaleWorkspaces($root, $leaseStat['uid']);
        } catch (\Throwable) {
            // Opportunistic maintenance must not prevent cover processing.
        }

        return [$directory, $lease];
    }

    protected function temporaryRoot(): string
    {
        // A new file's owner is the effective UID, including PHP builds without POSIX.
        $probe = @tmpfile();
        if ($probe === false) {
            throw new \RuntimeException('Unable to determine cover temporary storage owner.');
        }
        try {
            $stat = fstat($probe);
            if ($stat === false || !isset($stat['uid']) || !is_int($stat['uid']) || $stat['uid'] < 0) {
                throw new \RuntimeException('Unable to determine cover temporary storage owner.');
            }

            return sys_get_temp_dir() . '/' . self::TEMP_DIRECTORY . '-' . $stat['uid'];
        } finally {
            fclose($probe);
        }
    }

    private function removeStaleWorkspaces(string $root, int $owner): void
    {
        try {
            $entries = new \FilesystemIterator($root);
        } catch (\UnexpectedValueException) {
            return;
        }

        $scanned = 0;
        $cutoff = time() - self::STALE_AFTER_SECONDS;
        foreach ($entries as $entry) {
            if (++$scanned > self::CLEANUP_SCAN_LIMIT) {
                break;
            }
            if (!preg_match('/\A[a-f0-9]{32}\z/', $entry->getFilename())) {
                continue;
            }
            $directory = $entry->getPathname();
            $stat = $this->privateDirectoryStat($directory);
            if ($stat === false || $stat['uid'] !== $owner || $stat['mtime'] > $cutoff) {
                continue;
            }
            $lockStat = @lstat($directory . '/.lock');
            if ($lockStat === false) {
                $current = $this->privateDirectoryStat($directory);
                if ($this->sameFile($stat, $current) && $current['mtime'] <= $cutoff) {
                    // rmdir atomically refuses nonempty directories, including a newly created lease.
                    @rmdir($directory);
                }
                continue;
            }
            if (!$this->regularFileStat($lockStat, $owner) || $lockStat['mtime'] > $cutoff) {
                continue;
            }

            $lease = @fopen($directory . '/.lock', 'r+b');
            if ($lease === false) {
                continue;
            }
            try {
                if (flock($lease, LOCK_EX | LOCK_NB)
                    && $this->sameFile($lockStat, fstat($lease))
                    && $this->sameFile($stat, $this->privateDirectoryStat($directory))) {
                    $this->removeTemporaryWorkspace($directory, $lease);
                }
            } finally {
                fclose($lease);
            }
        }
    }

    private function removeTemporaryWorkspace(string $directory, $lease): void
    {
        $leaseStat = fstat($lease);
        $stat = $this->privateDirectoryStat($directory);
        if ($stat === false || $stat['uid'] !== $leaseStat['uid']
            || !$this->regularFileStat($leaseStat, $stat['uid'])
            || !$this->sameFile($leaseStat, @lstat($directory . '/.lock'))) {
            return;
        }

        try {
            $entries = new \FilesystemIterator($directory);
        } catch (\UnexpectedValueException) {
            return;
        }
        $files = [];
        foreach ($entries as $entry) {
            $name = $entry->getFilename();
            if ($name === '.lock') {
                continue;
            }
            $path = $entry->getPathname();
            $fileStat = @lstat($path);
            if (!in_array($name, ['input.pdf', 'cover.jpg'], true)
                || !$this->regularFileStat($fileStat, $stat['uid'])) {
                return;
            }
            $files[$path] = $fileStat;
        }

        foreach ($files as $path => $fileStat) {
            if (!$this->sameFile($fileStat, @lstat($path)) || !@unlink($path)) {
                return;
            }
        }
        if ($this->sameFile($leaseStat, @lstat($directory . '/.lock'))
            && @unlink($directory . '/.lock')) {
            @rmdir($directory);
        }
    }

    private function privateDirectoryStat(string $path): array|false
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat !== false && ($stat['mode'] & 0170000) === 0040000
            && ($stat['mode'] & 0777) === 0700 ? $stat : false;
    }

    private function regularFileStat(array|false $stat, int $owner): bool
    {
        return $stat !== false && ($stat['mode'] & 0170000) === 0100000
            && $stat['uid'] === $owner && $stat['nlink'] === 1;
    }

    private function sameFile(array|false $first, array|false $second): bool
    {
        return $first !== false && $second !== false
            && $first['dev'] === $second['dev'] && $first['ino'] === $second['ino']
            && $first['uid'] === $second['uid'] && $first['mode'] === $second['mode'];
    }
}
