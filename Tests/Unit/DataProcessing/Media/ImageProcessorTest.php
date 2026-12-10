<?php

declare(strict_types=1);

namespace Cpsit\BravoHandlebarsContent\Tests\Unit\DataProcessing\Media;

use Cpsit\BravoHandlebarsContent\DataProcessing\Media\ImageProcessor;
use Cpsit\BravoHandlebarsContent\Service\LinkService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationPathDoesNotExistException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Extbase\Service\ImageService;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * @covers \Cpsit\BravoHandlebarsContent\DataProcessing\Media\ImageProcessor
 *
 * @internal
 */
final class ImageProcessorTest extends UnitTestCase
{
    private ImageService&MockObject $imageService;

    private ExtensionConfiguration&MockObject $extensionConfiguration;

    private FileInterface&MockObject $file;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'gif,jpg,jpeg,png,webp,svg';
        $this->imageService = $this->createMock(ImageService::class);
        $this->extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $this->file = $this->createMock(FileInterface::class);
        $this->imageService->method('getImageUri')
            ->willReturnCallback(static fn(ProcessedFile $image): string => '/' . $image->getProperty('name'));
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
        $subject = new class ($this->imageService, new LinkService($this->createMock(ContentObjectRenderer::class))) extends ImageProcessor {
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
        $subject = new class ($this->imageService, new LinkService($this->createMock(ContentObjectRenderer::class)), $this->extensionConfiguration) extends ImageProcessor {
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
        $this->extensionConfiguration->expects(self::once())
            ->method('get')
            ->with('bravo_handlebars_content', 'image/additionalFormats')
            ->willReturn('webp');
        $subject = new class ($this->imageService, new LinkService($this->createMock(ContentObjectRenderer::class)), $this->extensionConfiguration) extends ImageProcessor {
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
        $subject->setContentObjectRenderer($this->createMock(ContentObjectRenderer::class));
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
        $subject->setContentObjectRenderer($this->createMock(ContentObjectRenderer::class));
        $config = ['image' => ['cropVariants' => ['default' => $this->srcset()]]];

        $result = $subject->process($this->file, $config);

        self::assertArrayHasKey('sourceSWebp', $result['variants']['default']);
    }

    private function createSubject(?string $extensionSetting = null): object
    {
        $this->extensionConfiguration->method('get')->willReturn($extensionSetting ?? '');

        return new class ($this->imageService, new LinkService($this->createMock(ContentObjectRenderer::class)), $this->extensionConfiguration) extends ImageProcessor {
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
     * @return ProcessedFile&MockObject
     */
    private function createProcessed(string $extension, string $name, bool $usesOriginal = false): ProcessedFile
    {
        $processed = $this->createMock(ProcessedFile::class);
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
            ->willReturnCallback(fn(FileInterface $file, array $instructions): ProcessedFile => isset($instructions['fileExtension'])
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
