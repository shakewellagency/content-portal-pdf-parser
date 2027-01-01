<?php

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PackageInitializes\GetS3ParserFileTempAction;
use Shakewellagency\ContentPortalPdfParser\Features\Packages\Actions\PDFPageParsers\CoverPhotoAction;

$makeCoverAction = static function (string $root): CoverPhotoAction {
    return new class($root) extends CoverPhotoAction {
        public function __construct(private string $root) {}
        protected function temporaryRoot(): string { return $this->root; }
    };
};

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

it('preserves the Imagick exception and safe diagnostics without leaking page-one temporary files', function () use ($makeCoverAction) {
    if (!extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is not installed.');
    }

    Storage::fake('local');
    $contents = 'invalid-cover-' . bin2hex(random_bytes(16));
    Storage::disk('local')->put('fixtures/invalid.pdf', $contents);
    $package = (object) [
        'id' => '123e4567-e89b-42d3-a456-426614174000',
        'file_path' => 'fixtures/invalid.pdf',
        'file_type' => 'application/pdf',
        'hash' => 'synthetic',
    ];
    $rendition = new class {
        public $cover_photo_path = 'existing-cover';
        public bool $saved = false;
        public function save(): void { $this->saved = true; }
    };
    $warning = null;
    $paths = [];
    $root = sys_get_temp_dir() . '/cover-test-' . bin2hex(random_bytes(16));
    $action = $makeCoverAction($root);
    Log::shouldReceive('warning')->once()->withArgs(function ($message, $context) use (&$warning, &$paths, $root) {
        $warning = [$message, $context];
        $paths = glob($root . '/*', GLOB_ONLYDIR);
        return true;
    });

    $caught = null;
    try {
        $action->execute((object) ['page_no' => 1], $rendition, $package);
    } catch (\ImagickException $exception) {
        $caught = $exception;
    } finally {
        @rmdir($root);
    }

    expect($caught)->toBeInstanceOf(\ImagickException::class);
    expect($caught->getMessage())->not->toBe('Unable to read PDF cover image.');
    expect($warning)->toBe(['PDF cover image read failed.', [
        'package_id' => $package->id,
        'imagick_code' => (int) $caught->getCode(),
        'has_pdf_signature' => false,
        'ghostscript_executable_available' => (new \Symfony\Component\Process\ExecutableFinder)->find('gs') !== null,
    ]]);
    expect($rendition->saved)->toBeFalse();
    expect($rendition->cover_photo_path)->toBe('existing-cover');
    expect($paths)->toHaveCount(1);
    foreach ($paths as $path) {
        expect(file_exists($path))->toBeFalse();
    }
});

it('does not save a cover path when storage returns false', function () use ($makeCoverAction) {
    if (!extension_loaded('imagick') || \Imagick::queryFormats('PNG') === [] || \Imagick::queryFormats('JPEG') === []) {
        $this->markTestSkipped('Imagick PNG and JPEG support is required.');
    }

    // A generated PNG exercises local image encoding without a PDF delegate.
    $image = new \Imagick;
    $image->newImage(1, 1, 'white');
    $image->setImageFormat('png');
    $image->setImageProperty('comment', bin2hex(random_bytes(16)));
    $contents = $image->getImagesBlob();
    $image->clear();
    $image->destroy();
    $disk = \Mockery::mock();
    $disk->shouldReceive('get')->once()->with('fixtures/input.pdf')->andReturn($contents);
    $disk->shouldReceive('put')->once()->with('synthetic/assets/cover-photo.png', \Mockery::type('string'))->andReturn(false);
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    $rendition = new class {
        public $cover_photo_path = 'existing-cover';
        public bool $saved = false;
        public function save(): void { $this->saved = true; }
    };
    $package = (object) ['file_path' => 'fixtures/input.pdf', 'hash' => 'synthetic'];
    $root = sys_get_temp_dir() . '/cover-test-' . bin2hex(random_bytes(16));
    $action = $makeCoverAction($root);

    try {
        expect(fn () => $action->execute((object) ['page_no' => 1], $rendition, $package))
            ->toThrow(\RuntimeException::class, 'Unable to store cover image.');
    } finally {
        @rmdir($root);
    }
    expect($rendition->saved)->toBeFalse();
    expect($rendition->cover_photo_path)->toBe('existing-cover');
});

it('recovers an abandoned stale workspace while preserving an active lease', function () use ($makeCoverAction) {
    $root = sys_get_temp_dir() . '/cover-test-' . bin2hex(random_bytes(16));
    $action = $makeCoverAction($root);
    $create = new \ReflectionMethod(CoverPhotoAction::class, 'createTemporaryWorkspace');
    $remove = new \ReflectionMethod(CoverPhotoAction::class, 'removeTemporaryWorkspace');
    $workspaces = [];

    try {
        [$abandoned, $lease] = $create->invoke($action);
        $workspaces[] = [$abandoned, $lease];
        file_put_contents($abandoned . '/input.pdf', '%PDF-synthetic-fixture');
        touch($abandoned . '/.lock', time() - 10801);
        touch($abandoned, time() - 10801);

        $workspaces[] = $create->invoke($action);
        expect(file_exists($abandoned . '/input.pdf'))->toBeTrue();

        fclose($lease); // Models the OS releasing the lease after a worker exits.
        $workspaces[] = $create->invoke($action);
        expect(file_exists($abandoned))->toBeFalse();
    } finally {
        foreach ($workspaces as [$directory, $handle]) {
            if (is_resource($handle)) {
                $remove->invoke($action, $directory, $handle);
                fclose($handle);
            }
        }
        @rmdir($root);
    }
});

it('uses the creator UID namespace while leaving another UID namespace untouched', function () {
    $base = sys_get_temp_dir() . '/cover-test-' . bin2hex(random_bytes(16));
    mkdir($base, 0700);
    $probe = tmpfile();
    $owner = fstat($probe)['uid'];
    fclose($probe);
    $otherRoot = $base . '/content-portal-cover-v1-' . ($owner + 1);
    mkdir($otherRoot, 0700);
    file_put_contents($otherRoot . '/unrelated', 'synthetic-peer-namespace');
    $action = new class($base) extends CoverPhotoAction {
        public function __construct(private string $base) {}
        protected function temporaryRoot(): string { return $this->base . '/' . basename(parent::temporaryRoot()); }
    };
    $create = new \ReflectionMethod(CoverPhotoAction::class, 'createTemporaryWorkspace');
    $remove = new \ReflectionMethod(CoverPhotoAction::class, 'removeTemporaryWorkspace');
    $lease = null;

    try {
        [$directory, $lease] = $create->invoke($action);

        expect(dirname($directory))->toBe($base . '/content-portal-cover-v1-' . $owner);
        expect(file_get_contents($otherRoot . '/unrelated'))->toBe('synthetic-peer-namespace');
    } finally {
        if (is_resource($lease)) {
            $remove->invoke($action, $directory, $lease);
            fclose($lease);
            @rmdir(dirname($directory));
        }
        @unlink($otherRoot . '/unrelated');
        @rmdir($otherRoot);
        @rmdir($base);
    }
});

it('accepts a private setgid root and workspace', function () use ($makeCoverAction) {
    $root = sys_get_temp_dir() . '/cover-test-' . bin2hex(random_bytes(16));
    mkdir($root, 0700);
    chmod($root, 02700);
    clearstatcache(true, $root);
    if ((fileperms($root) & 02000) === 0) {
        @rmdir($root);
        $this->markTestSkipped('The filesystem does not retain setgid on directories.');
    }
    $action = $makeCoverAction($root);
    $create = new \ReflectionMethod(CoverPhotoAction::class, 'createTemporaryWorkspace');
    $remove = new \ReflectionMethod(CoverPhotoAction::class, 'removeTemporaryWorkspace');
    $lease = null;

    try {
        [$directory, $lease] = $create->invoke($action);
        clearstatcache(true, $directory);

        expect(fileperms($directory) & 0777)->toBe(0700);
        chmod($directory, 02700);
        clearstatcache(true, $directory);
        expect(fileperms($directory) & 02000)->toBe(02000);
    } finally {
        if (is_resource($lease)) {
            $remove->invoke($action, $directory, $lease);
            fclose($lease);
        }
        @rmdir($root);
    }
    expect(file_exists($directory))->toBeFalse();
});

it('removes only old empty workspaces without leases', function () use ($makeCoverAction) {
    $root = sys_get_temp_dir() . '/cover-test-' . bin2hex(random_bytes(16));
    mkdir($root, 0700);
    $empty = $root . '/' . str_repeat('a', 32);
    $nonempty = $root . '/' . str_repeat('b', 32);
    $recent = $root . '/' . str_repeat('c', 32);
    foreach ([$empty, $nonempty, $recent] as $path) {
        mkdir($path, 0700);
    }
    file_put_contents($nonempty . '/unrelated', 'synthetic-unrelated-file');
    touch($empty, time() - 10801);
    touch($nonempty, time() - 10801);
    $action = $makeCoverAction($root);
    $create = new \ReflectionMethod(CoverPhotoAction::class, 'createTemporaryWorkspace');
    $remove = new \ReflectionMethod(CoverPhotoAction::class, 'removeTemporaryWorkspace');
    $lease = null;

    try {
        [$directory, $lease] = $create->invoke($action);

        expect(file_exists($empty))->toBeFalse();
        expect(file_get_contents($nonempty . '/unrelated'))->toBe('synthetic-unrelated-file');
        expect(is_dir($recent))->toBeTrue();
    } finally {
        if (is_resource($lease)) {
            $remove->invoke($action, $directory, $lease);
            fclose($lease);
        }
        @unlink($nonempty . '/unrelated');
        foreach ([$empty, $nonempty, $recent] as $path) {
            @rmdir($path);
        }
        @rmdir($root);
    }
});
