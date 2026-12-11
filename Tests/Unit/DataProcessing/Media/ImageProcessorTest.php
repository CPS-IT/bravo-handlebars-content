<?php

declare(strict_types=1);

namespace Cpsit\BravoHandlebarsContent\Tests\Unit\DataProcessing\Media;

use Cpsit\BravoHandlebarsContent\DataProcessing\Media\ImageProcessor;
use Cpsit\BravoHandlebarsContent\Service\LinkService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationPathDoesNotExistException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Extbase\Service\ImageService;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * @internal
 */
#[CoversClass(ImageProcessor::class)]
final class ImageProcessorTest extends UnitTestCase
{
    private ImageService&Stub $imageService;

    private ExtensionConfiguration&Stub $extensionConfiguration;

    private FileInterface&Stub $file;

    private mixed $originalImageFileExt = null;

    private bool $hadImageFileExt = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->hadImageFileExt = isset($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext']);
        $this->originalImageFileExt = $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'gif,jpg,jpeg,png,webp,svg';
        $this->imageService = $this->createStub(ImageService::class);
        $this->extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $this->file = $this->createStub(FileInterface::class);
        $this->imageService->method('getImageUri')
            ->willReturnCallback(static fn (ProcessedFile $image): string => '/' . $image->getProperty('name'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->hadImageFileExt) {
            $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = $this->originalImageFileExt;
        } else {
            unset($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext']);
        }

        parent::tearDown();
    }

    #[Test]
    #[DataProvider('convertibleExtensionProvider')]
    public function additionalFormatIsAddedForConvertibleOriginals(string $extension): void
    {
        $this->mockProcessing($extension, $this->createProcessed('webp', 'converted.webp'));

        $result = $this->createSubject()->callProcessCropVariant($this->srcset(), $this->file, ['webp']);

        self::assertSame(['sourceS', 'sourceSWebp', 'sourceM', 'sourceMWebp'], array_keys($result));
        self::assertSame(['src' => '/converted.webp', 'width' => 100, 'height' => 50], $result['sourceSWebp']);
        self::assertSame('/original.' . $extension, $result['sourceS']['src']);
    }

    public static function convertibleExtensionProvider(): array
    {
        return ['jpg' => ['jpg'], 'jpeg' => ['jpeg'], 'png' => ['png'], 'uppercase JPG' => ['JPG']];
    }

    #[Test]
    #[DataProvider('nonConvertibleExtensionProvider')]
    public function noAdditionalFormatIsAddedForOtherOriginals(string $extension): void
    {
        $this->mockProcessing($extension, $this->createProcessed('webp', 'converted.webp'));

        $result = $this->createSubject()->callProcessCropVariant($this->srcset(), $this->file, ['webp']);

        self::assertSame(['sourceS', 'sourceM'], array_keys($result));
    }

    public static function nonConvertibleExtensionProvider(): array
    {
        return ['gif' => ['gif'], 'svg' => ['svg'], 'webp' => ['webp']];
    }

    #[Test]
    public function tifOriginalProcessedToPngGetsAdditionalFormat(): void
    {
        // processed variant of a tif has the png default target extension
        $this->mockProcessing('png', $this->createProcessed('webp', 'converted.webp'));

        $result = $this->createSubject()->callProcessCropVariant($this->srcset(), $this->file, ['webp']);

        self::assertArrayHasKey('sourceSWebp', $result);
    }

    #[Test]
    #[DataProvider('failedConversionProvider')]
    public function noAdditionalFormatIsAddedWhenConversionFailed(string $extension, bool $usesOriginal): void
    {
        $this->mockProcessing('jpg', $this->createProcessed($extension, 'failed.jpg', $usesOriginal));

        $result = $this->createSubject()->callProcessCropVariant($this->srcset(), $this->file, ['webp']);

        self::assertSame(['sourceS', 'sourceM'], array_keys($result));
    }

    public static function failedConversionProvider(): array
    {
        return [
            'uses original file' => ['webp', true],
            'wrong extension' => ['jpg', false],
        ];
    }

    #[Test]
    public function noAdditionalFormatIsAddedWithoutFormats(): void
    {
        $this->mockProcessing('jpg', $this->createProcessed('webp', 'converted.webp'));

        $result = $this->createSubject()->callProcessCropVariant($this->srcset(), $this->file, []);

        self::assertSame(['sourceS', 'sourceM'], array_keys($result));
    }

    #[Test]
    public function additionalFormatReusesProcessingInstructionsWithFileExtension(): void
    {
        $instructions = [];
        $this->imageService->method('applyProcessingInstructions')
            ->willReturnCallback(function (FileInterface $file, array $given) use (&$instructions): ProcessedFile {
                $instructions[] = $given;

                return $this->createProcessed(isset($given['fileExtension']) ? 'webp' : 'jpg', 'x');
            });

        $this->createSubject()->callProcessCropVariant(['srcset' => ['sourceS' => ['width' => '100', 'maxHeight' => '200']]], $this->file, ['webp']);

        self::assertCount(2, $instructions);
        self::assertArrayNotHasKey('fileExtension', $instructions[0]);
        self::assertSame('webp', $instructions[1]['fileExtension']);
        self::assertSame($instructions[0], array_diff_key($instructions[1], ['fileExtension' => true]));
        self::assertSame('100', $instructions[1]['width']);
        self::assertSame('200', $instructions[1]['maxHeight']);
    }

    #[Test]
    public function fallbackWithoutSrcsetIsUnchanged(): void
    {
        $this->imageService = $this->createMock(ImageService::class);
        $this->imageService->method('getImageUri')
            ->willReturnCallback(static fn (ProcessedFile $image): string => '/' . $image->getProperty('name'));
        $this->imageService->expects(self::once())
            ->method('applyProcessingInstructions')
            ->willReturn($this->createProcessed('jpg', 'plain.jpg'));

        $result = $this->createSubject()->callProcessCropVariant(['width' => '100'], $this->file, ['webp']);

        self::assertSame(['src' => '/plain.jpg', 'width' => 100, 'height' => 50], $result);
    }

    #[Test]
    public function extensionConfigurationIsUsedAsDefault(): void
    {
        $subject = $this->createSubject('webp');

        self::assertSame(['webp'], $subject->callResolveAdditionalFormats([]));
    }

    #[Test]
    public function typoScriptOptionOverridesExtensionConfiguration(): void
    {
        $subject = $this->createSubject('webp');

        self::assertSame(['png'], $subject->callResolveAdditionalFormats(['additionalFormats' => 'png']));
    }

    #[Test]
    public function emptyTypoScriptOptionDisablesFormats(): void
    {
        $subject = $this->createSubject('webp');

        self::assertSame([], $subject->callResolveAdditionalFormats(['additionalFormats' => '']));
    }

    #[Test]
    public function formatsAreNormalizedAndLimitedToConfiguredImageFileExtensions(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'jpg, PNG,webp';
        $subject = $this->createSubject();

        self::assertSame(['webp', 'png'], $subject->callResolveAdditionalFormats(['additionalFormats' => ' WebP, avif,webp , png,']));
    }

    #[Test]
    public function noFormatsAreResolvedWithoutImageFileExtensions(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext']);

        self::assertSame([], $this->createSubject()->callResolveAdditionalFormats(['additionalFormats' => 'webp']));
    }

    #[Test]
    public function noFormatsAreResolvedWithoutExtensionConfiguration(): void
    {
        $subject = new class($this->imageService, new LinkService($this->createStub(ContentObjectRenderer::class))) extends ImageProcessor {
            public function callResolveAdditionalFormats(array $config): array
            {
                return $this->resolveAdditionalFormats($config);
            }
        };

        self::assertSame([], $subject->callResolveAdditionalFormats([]));
    }

    #[Test]
    #[DataProvider('missingConfigurationProvider')]
    public function missingExtensionConfigurationResultsInNoFormats(\Throwable $exception): void
    {
        $this->extensionConfiguration->method('get')->willThrowException($exception);
        $subject = new class($this->imageService, new LinkService($this->createStub(ContentObjectRenderer::class)), $this->extensionConfiguration) extends ImageProcessor {
            public function callResolveAdditionalFormats(array $config): array
            {
                return $this->resolveAdditionalFormats($config);
            }
        };

        self::assertSame([], $subject->callResolveAdditionalFormats([]));
    }

    public static function missingConfigurationProvider(): array
    {
        return [
            'extension not configured' => [new ExtensionConfigurationExtensionNotConfiguredException()],
            'path missing' => [new ExtensionConfigurationPathDoesNotExistException()],
        ];
    }

    #[Test]
    public function extensionConfigurationIsReadFromExpectedPath(): void
    {
        $this->extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $this->extensionConfiguration->expects(self::once())
            ->method('get')
            ->with('bravo_handlebars_content', 'image/additionalFormats')
            ->willReturn('webp');
        $subject = new class($this->imageService, new LinkService($this->createStub(ContentObjectRenderer::class)), $this->extensionConfiguration) extends ImageProcessor {
            public function callResolveAdditionalFormats(array $config): array
            {
                return $this->resolveAdditionalFormats($config);
            }
        };

        self::assertSame(['webp'], $subject->callResolveAdditionalFormats([]));
    }

    #[Test]
    public function processPassesTypoScriptFormatsToCropVariants(): void
    {
        $this->mockProcessing('jpg', $this->createProcessed('webp', 'converted.webp'));
        $this->file->method('hasProperty')->willReturn(false);
        $subject = $this->createSubject('');
        $subject->setContentObjectRenderer($this->createStub(ContentObjectRenderer::class));
        $config = ['image' => ['additionalFormats' => 'webp', 'cropVariants' => ['default' => $this->srcset()]]];

        $result = $subject->process($this->file, $config);

        self::assertSame(['sourceS', 'sourceSWebp', 'sourceM', 'sourceMWebp'], array_keys($result['variants']['default']));
    }

    #[Test]
    public function processUsesExtensionConfigurationWithoutTypoScriptOption(): void
    {
        $this->mockProcessing('jpg', $this->createProcessed('webp', 'converted.webp'));
        $this->file->method('hasProperty')->willReturn(false);
        $subject = $this->createSubject('webp');
        $subject->setContentObjectRenderer($this->createStub(ContentObjectRenderer::class));
        $config = ['image' => ['cropVariants' => ['default' => $this->srcset()]]];

        $result = $subject->process($this->file, $config);

        self::assertArrayHasKey('sourceSWebp', $result['variants']['default']);
    }

    #[Test]
    public function failedAdditionalFormatIsSkippedAndLogged(): void
    {
        $original = $this->createProcessed('jpg', 'original.jpg');
        $this->imageService->method('applyProcessingInstructions')
            ->willReturnCallback(static fn (FileInterface $file, array $instructions): ProcessedFile => isset($instructions['fileExtension'])
                ? throw new \RuntimeException('conversion failed')
                : $original);
        $this->file->method('getIdentifier')->willReturn('/user_upload/a.jpg');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))
            ->method('warning')
            ->with(
                self::anything(),
                self::callback(static fn (array $context): bool => $context['file'] === '/user_upload/a.jpg'
                    && $context['format'] === 'webp'
                    && $context['exception'] === 'conversion failed')
            );
        $subject = $this->createSubject();
        $subject->setLogger($logger);

        $result = $subject->callProcessCropVariant($this->srcset(), $this->file, ['webp']);

        self::assertSame(['sourceS', 'sourceM'], array_keys($result));
        self::assertArrayNotHasKey('sourceSWebp', $result);
    }

    #[Test]
    #[DataProvider('sameExtensionProvider')]
    public function formatEqualToOriginalExtensionIsSkipped(string $originalExtension, string $format): void
    {
        $this->file = $this->createStub(FileInterface::class);
        $this->file->method('getExtension')->willReturn($originalExtension);
        $instructions = [];
        $this->imageService->method('applyProcessingInstructions')
            ->willReturnCallback(function (FileInterface $file, array $given) use (&$instructions): ProcessedFile {
                $instructions[] = $given;

                return $this->createProcessed('png', 'x.png');
            });

        $result = $this->createSubject()->callProcessCropVariant($this->srcset(), $this->file, [$format]);

        self::assertSame(['sourceS', 'sourceM'], array_keys($result));
        self::assertCount(2, $instructions);
        self::assertArrayNotHasKey('fileExtension', $instructions[0]);
    }

    public static function sameExtensionProvider(): array
    {
        return [
            'png' => ['png', 'png'],
            'uppercase original' => ['PNG', 'png'],
            'jpeg original, jpg format' => ['jpeg', 'jpg'],
            'jpg original, jpeg format' => ['jpg', 'jpeg'],
        ];
    }

    #[Test]
    public function cropAreaIsPassedToOriginalAndAdditionalFormat(): void
    {
        $file = $this->createStub(FileReference::class);
        $file->method('getProperty')->willReturnMap([
            ['crop', '{"default":{"cropArea":{"x":0.1,"y":0.2,"width":0.5,"height":0.5},"selectedRatio":"NaN","focusArea":null}}'],
            ['width', 1000],
            ['height', 500],
        ]);
        $file->method('getExtension')->willReturn('jpg');
        $instructions = [];
        $this->imageService->method('applyProcessingInstructions')
            ->willReturnCallback(function (FileInterface $file, array $given) use (&$instructions): ProcessedFile {
                $instructions[] = $given;

                return $this->createProcessed(isset($given['fileExtension']) ? 'webp' : 'jpg', 'x');
            });

        $this->createSubject()->callProcessCropVariant(['srcset' => ['sourceS' => ['width' => '100']]], $file, ['webp']);

        self::assertCount(2, $instructions);
        self::assertNotNull($instructions[0]['crop']);
        self::assertEquals(['x' => 100.0, 'y' => 100.0, 'width' => 500.0, 'height' => 250.0], $instructions[0]['crop']->asArray());
        self::assertEquals($instructions[0]['crop'], $instructions[1]['crop']);
    }

    #[Test]
    public function nonStringTypoScriptOptionFallsBackToExtensionConfiguration(): void
    {
        $subject = $this->createSubject('webp');

        self::assertSame(['webp'], $subject->callResolveAdditionalFormats(['additionalFormats' => ['png' => 'png']]));
    }

    private function createSubject(?string $extensionSetting = null): object
    {
        $this->extensionConfiguration->method('get')->willReturn($extensionSetting ?? '');

        return new class($this->imageService, new LinkService($this->createStub(ContentObjectRenderer::class)), $this->extensionConfiguration) extends ImageProcessor {
            public function callResolveAdditionalFormats(array $config): array
            {
                return $this->resolveAdditionalFormats($config);
            }

            public function callProcessCropVariant(array $config, FileInterface $file, array $formats): array
            {
                return $this->processCropVariant('default', $config, $file, $formats);
            }
        };
    }

    /**
     * @return ProcessedFile&Stub
     */
    private function createProcessed(string $extension, string $name, bool $usesOriginal = false): ProcessedFile
    {
        $processed = $this->createStub(ProcessedFile::class);
        $processed->method('getExtension')->willReturn($extension);
        $processed->method('usesOriginalFile')->willReturn($usesOriginal);
        $processed->method('getProperty')->willReturnMap([
            ['name', $name],
            ['width', 100],
            ['height', 50],
        ]);

        return $processed;
    }

    /**
     * Original variant gets $originalExtension, requests with fileExtension get $converted
     */
    private function mockProcessing(string $originalExtension, ProcessedFile $converted): void
    {
        $this->imageService->method('applyProcessingInstructions')
            ->willReturnCallback(fn (FileInterface $file, array $instructions): ProcessedFile => isset($instructions['fileExtension'])
                ? $converted
                : $this->createProcessed($originalExtension, 'original.' . $originalExtension));
    }

    private function srcset(): array
    {
        return [
            'srcset' => [
                'sourceS' => ['width' => '100', 'maxHeight' => '200'],
                'sourceM' => ['width' => '200'],
            ],
        ];
    }
}
