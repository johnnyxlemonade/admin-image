<?php

declare(strict_types=1);

/*
 * This file is part of the Lemonade Framework.
 *
 * (c) Jan Mudrak <honzamudrak@gmail.com>
 *
 * This source file is licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lemonade\Image\Tests\Unit;

use Lemonade\Framework\Core\Context\ApplicationContext;
use Lemonade\Framework\Core\Context\DebugMode;
use Lemonade\Framework\Core\Context\Environment;
use Lemonade\Framework\Core\Context\Path;
use Lemonade\Framework\Core\Http\ResponseBuilder;
use Lemonade\Framework\Filesystem\DirectoryPathGenerator;
use Lemonade\Framework\Filesystem\Filesystem;
use Lemonade\Framework\Filesystem\Manager\DirectoryManager;
use Lemonade\Framework\Filesystem\Manager\FileManager;
use Lemonade\Framework\Filesystem\Manager\LockManager;
use Lemonade\Framework\Http\Response\Responses;
use Lemonade\Framework\Image\Contract\ImageVariantRendererInterface;
use Lemonade\Framework\Image\ImageVariantCache;
use Lemonade\Framework\Image\ImageVariantGenerator;
use Lemonade\Framework\Image\ImageVariantPathResolver;
use Lemonade\Framework\Image\Value\EncodedImage;
use Lemonade\Framework\Image\Value\ImageAsset;
use Lemonade\Framework\Image\Value\ImageBackground;
use Lemonade\Framework\Image\Value\ImageDimensions;
use Lemonade\Framework\Image\Value\ImageFormat;
use Lemonade\Framework\Image\Value\ImageOriginalReference;
use Lemonade\Framework\Image\Value\ImageQuality;
use Lemonade\Framework\Image\Value\ImageSource;
use Lemonade\Framework\Image\Value\ImageVariantDefinition;
use Lemonade\Image\Contract\ImageAssetResolverInterface;
use Lemonade\Image\Http\Controller\ImageController;
use Lemonade\Image\ImageUrlGenerator;
use Lemonade\Image\ImageVariantRegistry;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ImageControllerTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/lemonade-image-controller-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/storage/uploads/images/originals', 0775, true);
        mkdir($this->root . '/public', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testItReturns404ForUnknownVariantInvalidIdAndMissingImage(): void
    {
        $controller = $this->controller();

        $request = $this->request();

        self::assertSame(404, $controller->show('unknown', '123', $request)->getStatusCode());
        self::assertSame(404, $controller->show('card', 'missing', $request)->getStatusCode());
        self::assertSame(404, $controller->show('card', '456', $request)->getStatusCode());
    }

    public function testItStreamsFrameworkGeneratedVariantWithCorrectMimeAndCacheHit(): void
    {
        [$controller, $renderer] = $this->controllerWithRenderer();

        $first = $controller->show('card', '123', $this->request());
        $second = $controller->show('card', '123', $this->request());

        self::assertSame(200, $first->getStatusCode());
        self::assertSame('image/webp', $first->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $first->getHeaderLine('X-Content-Type-Options'));
        self::assertNotSame('', $first->getHeaderLine('ETag'));
        self::assertNotSame('', $first->getHeaderLine('Last-Modified'));
        self::assertSame('variant', (string) $first->getBody());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame($first->getHeaderLine('ETag'), $second->getHeaderLine('ETag'));
        self::assertStringStartsWith('W/"', $first->getHeaderLine('ETag'));
        self::assertSame(1, $renderer->calls);
    }

    public function testItStreamsStoredCanonicalOriginalWithoutRenderingVariant(): void
    {
        [$controller, $renderer] = $this->storedOriginal();

        $response = $controller->show(
            ImageUrlGenerator::ORIGINAL_ROUTE_VARIANT,
            '123',
            $this->request(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
        self::assertSame('original', (string) $response->getBody());
        self::assertSame(
            $response->getHeaderLine('ETag'),
            $controller->show('original', '123', $this->request())->getHeaderLine('ETag'),
        );
        self::assertStringStartsWith('W/"', $response->getHeaderLine('ETag'));
        self::assertSame(0, $renderer->calls);
    }

    public function testItReturns304ForMatchingEtagWithoutStreamingTheBody(): void
    {
        [$controller, $renderer] = $this->controllerWithRenderer();
        $first = $controller->show('card', '123', $this->request());

        $response = $controller->show(
            'card',
            '123',
            $this->request()->withHeader('If-None-Match', $first->getHeaderLine('ETag')),
        );

        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Content-Type'));
        self::assertSame('', $response->getHeaderLine('Content-Length'));
        self::assertSame('public, max-age=0, must-revalidate', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame($first->getHeaderLine('ETag'), $response->getHeaderLine('ETag'));
        self::assertSame($first->getHeaderLine('Last-Modified'), $response->getHeaderLine('Last-Modified'));
        self::assertSame(1, $renderer->calls);
    }

    public function testItReturns304ForUnchangedLastModifiedWhenEtagIsAbsent(): void
    {
        [$controller] = $this->controllerWithRenderer();
        $first = $controller->show('card', '123', $this->request());

        $response = $controller->show(
            'card',
            '123',
            $this->request()->withHeader('If-Modified-Since', $first->getHeaderLine('Last-Modified')),
        );

        self::assertSame(304, $response->getStatusCode());
    }

    public function testIfNoneMatchTakesPrecedenceOverIfModifiedSince(): void
    {
        [$controller] = $this->controllerWithRenderer();
        $first = $controller->show('card', '123', $this->request());
        foreach (['"different-representation"', '', 'invalid'] as $etag) {
            $request = $this->request()
                ->withHeader('If-None-Match', $etag)
                ->withHeader('If-Modified-Since', $first->getHeaderLine('Last-Modified'));

            self::assertSame(200, $controller->show('card', '123', $request)->getStatusCode());
        }

        $strongEquivalent = substr($first->getHeaderLine('ETag'), 2);
        foreach ([$strongEquivalent, '"other", ' . $strongEquivalent, '"other,tag", ' . $strongEquivalent, '*'] as $etag) {
            $request = $this->request()
                ->withHeader('If-None-Match', $etag)
                ->withHeader('If-Modified-Since', 'Sun, 06 Nov 1994 08:49:37 GMT');

            self::assertSame(304, $controller->show('card', '123', $request)->getStatusCode());
        }
    }

    public function testEtagDoesNotReadContentWhenImmutableSourceMetadataIsUnchanged(): void
    {
        [$controller, $renderer, $path] = $this->storedOriginal();
        $first = $controller->show('original', '123', $this->request());
        $modifiedAt = filemtime($path);
        self::assertIsInt($modifiedAt);

        file_put_contents($path, 'replaced');
        touch($path, $modifiedAt);
        $request = $this->request()
            ->withHeader('If-None-Match', $first->getHeaderLine('ETag'))
            ->withHeader('If-Modified-Since', $first->getHeaderLine('Last-Modified'));
        $response = $controller->show('original', '123', $request);

        self::assertSame(304, $response->getStatusCode());
        self::assertSame($first->getHeaderLine('ETag'), $response->getHeaderLine('ETag'));
        self::assertSame('', (string) $response->getBody());
        self::assertSame(0, $renderer->calls);
    }

    public function testReplacementSourceVersionChangesOriginalEtag(): void
    {
        [$firstController, , $path] = $this->storedOriginal('version-one');
        $first = $firstController->show('original', '123', $this->request());
        $firstVariant = $firstController->show('card', '123', $this->request());
        file_put_contents($path, 'replaced');

        [$replacementController] = $this->controllerWithRenderer(sourceVersion: 'version-two');
        $response = $replacementController->show(
            'original',
            '123',
            $this->request()->withHeader('If-None-Match', $first->getHeaderLine('ETag')),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertNotSame($first->getHeaderLine('ETag'), $response->getHeaderLine('ETag'));
        self::assertSame('replaced', (string) $response->getBody());

        $variant = $replacementController->show(
            'card',
            '123',
            $this->request()->withHeader('If-None-Match', $firstVariant->getHeaderLine('ETag')),
        );
        self::assertSame(200, $variant->getStatusCode());
        self::assertNotSame($firstVariant->getHeaderLine('ETag'), $variant->getHeaderLine('ETag'));
    }

    public function testVariantDefinitionAndNameProduceDistinctEtags(): void
    {
        [$controller] = $this->controllerWithRenderer();
        $card = $controller->show('card', '123', $this->request());
        $thumbnail = $controller->show('thumbnail', '123', $this->request());

        $changedDefinition = new ImageVariantDefinition(
            new ImageDimensions(320, 180),
            ImageFormat::Jpeg,
            ImageQuality::fromInt(75),
            ImageBackground::color('#ffffff'),
        );
        [$changedController] = $this->controllerWithRenderer(cardDefinition: $changedDefinition);
        $changed = $changedController->show('card', '123', $this->request());

        self::assertNotSame($card->getHeaderLine('ETag'), $thumbnail->getHeaderLine('ETag'));
        self::assertNotSame($card->getHeaderLine('ETag'), $changed->getHeaderLine('ETag'));
    }

    public function testInvalidHttpDatesAreIgnored(): void
    {
        [$controller] = $this->controllerWithRenderer();
        foreach (['', 'tomorrow', 'not a date', 'Wed, 31 Feb 2094 08:49:37 GMT', 'Sun, 06 Nov 2094 08:49:37 UTC', 'Sun, 06 Nov 1994 08:49:37 GMT, Sun, 06 Nov 1994 08:49:37 GMT'] as $date) {
            $response = $controller->show('card', '123', $this->request()->withHeader('If-Modified-Since', $date));
            self::assertSame(200, $response->getStatusCode(), $date);
        }
    }

    public function testAllHttpDateFormatsAreAccepted(): void
    {
        [$controller, , $path] = $this->storedOriginal();
        touch($path, 784111777);
        foreach (['Sun, 06 Nov 1994 08:49:37 GMT', 'Sunday, 06-Nov-94 08:49:37 GMT', 'Sun Nov  6 08:49:37 1994'] as $date) {
            $response = $controller->show('original', '123', $this->request()->withHeader('If-Modified-Since', $date));
            self::assertSame(304, $response->getStatusCode(), $date);
        }
        $older = $controller->show('original', '123', $this->request()->withHeader('If-Modified-Since', 'Sun, 06 Nov 1994 08:49:36 GMT'));
        self::assertSame(200, $older->getStatusCode());
    }

    public function testFutureMtimeIsClampedForHeadersAndConditionalComparison(): void
    {
        [$controller, , $path] = $this->storedOriginal();
        touch($path, time() + 86400);
        $before = time();
        $request = $this->request()->withHeader('If-Modified-Since', gmdate('D, d M Y H:i:s', $before + 60) . ' GMT');
        $response = $controller->show('original', '123', $request);
        $modifiedAt = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s T', $response->getHeaderLine('Last-Modified'));

        self::assertInstanceOf(\DateTimeImmutable::class, $modifiedAt);
        self::assertGreaterThanOrEqual($before, $modifiedAt->getTimestamp());
        self::assertLessThanOrEqual(time(), $modifiedAt->getTimestamp());
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    /**
     * @return array{ImageController, RecordingControllerVariantRenderer, string}
     */
    private function storedOriginal(string $sourceVersion = 'version123'): array
    {
        [$controller, $renderer, $paths] = $this->controllerWithRenderer(sourceVersion: $sourceVersion);
        $asset = (new RecordingAssetResolver($sourceVersion))->resolve(123);
        self::assertInstanceOf(ImageAsset::class, $asset);
        $path = $paths->originalPath($asset);
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, 'original');

        return [$controller, $renderer, $path];
    }

    private function request(): ServerRequest
    {
        return new ServerRequest('GET', '/api/image/card/123');
    }

    private function controller(): ImageController
    {
        return $this->controllerWithRenderer()[0];
    }

    /**
     * @return array{ImageController, RecordingControllerVariantRenderer, ImageVariantPathResolver}
     */
    private function controllerWithRenderer(
        string $sourceVersion = 'version123',
        ?ImageVariantDefinition $cardDefinition = null,
    ): array {
        $context = new ApplicationContext(
            Environment::Testing,
            new Path($this->root, $this->root . '/public'),
            DebugMode::disabled(),
        );
        $registry = new ImageVariantRegistry();
        $registry->register('card', $cardDefinition ?? new ImageVariantDefinition(
            new ImageDimensions(320, 180),
            ImageFormat::Webp,
            ImageQuality::fromInt(82),
            ImageBackground::color('#ffffff'),
        ));
        $registry->register('thumbnail', new ImageVariantDefinition(
            new ImageDimensions(120, 120),
            ImageFormat::Webp,
            ImageQuality::fromInt(82),
            ImageBackground::color('#ffffff'),
        ));
        $paths = new ImageVariantPathResolver($context, new DirectoryPathGenerator());
        $filesystem = new Filesystem(
            new DirectoryManager(),
            new FileManager(),
            new LockManager(new DirectoryManager()),
        );
        $renderer = new RecordingControllerVariantRenderer();
        $generator = new ImageVariantGenerator(
            new ImageVariantCache($filesystem, $paths),
            $paths,
            $renderer,
        );
        $factory = new Psr17Factory();

        return [
            new ImageController(
                $registry,
                new RecordingAssetResolver($sourceVersion),
                $generator,
                $paths,
                new Responses(new ResponseBuilder($factory, $factory)),
            ),
            $renderer,
            $paths,
        ];
    }

    private function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }

        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->remove($path . '/' . $entry);
        }

        rmdir($path);
    }
}

final class RecordingControllerVariantRenderer implements ImageVariantRendererInterface
{
    public int $calls = 0;

    public function render(
        ImageSource $source,
        ImageOriginalReference $original,
        ImageVariantDefinition $definition,
    ): EncodedImage {
        $this->calls++;

        return new EncodedImage('variant', $definition->format(), $definition->dimensions());
    }
}

/**
 * Resolves a single file ID without querying persistence
 */
final readonly class RecordingAssetResolver implements ImageAssetResolverInterface
{
    public function __construct(private string $sourceVersion = 'version123') {}

    public function resolve(int $fileId): ?ImageAsset
    {
        if ($fileId !== 123) {
            return null;
        }

        return new ImageAsset(
            'asset-123',
            new ImageOriginalReference(
                'images/testing/asset-123/original.png',
                $this->sourceVersion,
                ImageFormat::Png,
                new ImageDimensions(1, 1),
            ),
        );
    }
}
