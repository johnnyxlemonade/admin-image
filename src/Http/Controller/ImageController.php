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

namespace Lemonade\Image\Http\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Lemonade\Framework\Http\HttpStatus;
use Lemonade\Framework\Http\Response\Responses;
use Lemonade\Framework\Image\Exception\ImageException;
use Lemonade\Framework\Image\ImageVariantGenerator;
use Lemonade\Framework\Image\ImageVariantPathResolver;
use Lemonade\Framework\Image\Value\ImageAsset;
use Lemonade\Framework\Image\Value\ImageVariantDefinition;
use Lemonade\Framework\Image\Value\ImageVariantKey;
use Lemonade\Image\Contract\ImageAssetResolverInterface;
use Lemonade\Image\ImageUrlGenerator;
use Lemonade\Image\ImageVariantRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Delivers image variants and originals with versioned HTTP cache validation
 */
final readonly class ImageController
{
    /**
     * Connects source resolution, variant generation, and HTTP delivery
     */
    public function __construct(
        private ImageVariantRegistry $variants,
        private ImageAssetResolverInterface $sources,
        private ImageVariantGenerator $generator,
        private ImageVariantPathResolver $paths,
        private Responses $responses,
    ) {}

    /**
     * Streams an available image or returns 304 for a matching cache validator, otherwise 404
     */
    public function show(
        string $variant,
        string $fileId,
        ServerRequestInterface $request,
    ): ResponseInterface {
        $id = filter_var($fileId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || (string) $id !== $fileId) {
            return $this->notFound();
        }

        $asset = $this->sources->resolve($id);
        if ($asset === null) {
            return $this->notFound();
        }

        if ($variant === ImageUrlGenerator::ORIGINAL_ROUTE_VARIANT) {
            return $this->original($asset, $request);
        }

        $definition = $this->variants->get($variant);
        if ($definition === null) {
            return $this->notFound();
        }

        try {
            $reference = $this->generator->generate($asset, $definition);
        } catch (ImageException) {
            return $this->notFound();
        }

        return $this->responseForPath(
            path: $this->paths->variantPath($asset, $definition),
            contentType: $reference->format()->mimeType(),
            etag: $this->variantEtag($asset, $definition),
            request: $request,
        );
    }

    private function original(ImageAsset $asset, ServerRequestInterface $request): ResponseInterface
    {
        return $this->responseForPath(
            path: $this->paths->originalPath($asset),
            contentType: $asset->original()->format()->mimeType(),
            etag: $this->originalEtag($asset),
            request: $request,
        );
    }

    private function responseForPath(
        string $path,
        string $contentType,
        string $etag,
        ServerRequestInterface $request,
    ): ResponseInterface {
        clearstatcache();
        $size = @filesize($path);
        $modifiedAt = @filemtime($path);
        if (!is_int($size) || $size < 1 || !is_int($modifiedAt)) {
            return $this->notFound();
        }

        $modifiedAt = min($modifiedAt, time());
        $cacheHeaders = [
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modifiedAt) . ' GMT',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($this->isNotModified($request, $etag, $modifiedAt)) {
            $response = $this->responses
                ->text('', HttpStatus::NOT_MODIFIED->value)
                ->withoutHeader('Content-Type');
        } else {
            $response = $this->responses->stream(
                producer: fn(): Generator => $this->stream($path),
                contentType: $contentType,
                headers: ['Content-Length' => (string) $size],
            );
        }

        foreach ($cacheHeaders as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    private function isNotModified(ServerRequestInterface $request, string $etag, int $modifiedAt): bool
    {
        // Even an empty If-None-Match takes precedence over If-Modified-Since.
        if ($request->hasHeader('If-None-Match')) {
            return $this->matchesEtag($request->getHeaderLine('If-None-Match'), $etag);
        }

        $modifiedSince = $this->httpDateTimestamp(trim($request->getHeaderLine('If-Modified-Since')));

        return $modifiedSince !== null && $modifiedAt <= $modifiedSince;
    }

    private function matchesEtag(string $header, string $etag): bool
    {
        $opaqueTag = str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
        foreach ($this->entityTagCandidates($header) as $candidate) {
            if ($candidate === '*') {
                return true;
            }

            if (preg_match('/^(?:W\/)?("[\x21\x23-\x7E\x80-\xFF]*")$/D', $candidate, $matches) === 1
                && $matches[1] === $opaqueTag
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Splits an entity-tag list without treating a comma inside the quoted opaque tag as a separator
     *
     * @return list<string>
     */
    private function entityTagCandidates(string $header): array
    {
        $candidates = [];
        $start = 0;
        $quoted = false;
        $length = strlen($header);

        for ($position = 0; $position < $length; $position++) {
            if ($header[$position] === '"') {
                $quoted = !$quoted;

                continue;
            }

            if ($header[$position] === ',' && !$quoted) {
                $candidates[] = trim(substr($header, $start, $position - $start));
                $start = $position + 1;
            }
        }

        if ($quoted) {
            return [];
        }

        $candidates[] = trim(substr($header, $start));

        return $candidates;
    }

    private function originalEtag(ImageAsset $asset): string
    {
        $identity = implode("\0", [
            'original',
            $asset->id(),
            $asset->original()->sourceVersion(),
            $asset->original()->format()->value,
        ]);

        return $this->weakEtag(hash('sha256', $identity));
    }

    private function variantEtag(ImageAsset $asset, ImageVariantDefinition $definition): string
    {
        return $this->weakEtag(ImageVariantKey::from($asset, $definition)->value());
    }

    private function weakEtag(string $identity): string
    {
        return 'W/"' . $identity . '"';
    }

    private function httpDateTimestamp(string $value): ?int
    {
        $parts = explode(' ', $value, 2);
        if (count($parts) !== 2) {
            return null;
        }

        $timezone = new DateTimeZone('GMT');
        $formats = [
            'D, ' => 'd M Y H:i:s \G\M\T',
            'l, ' => 'd-M-y H:i:s \G\M\T',
            'D ' => 'M d H:i:s Y',
        ];

        foreach ($formats as $weekdayFormat => $dateFormat) {
            // Validate the weekday by round-tripping; parsing it could shift the date.
            $date = DateTimeImmutable::createFromFormat('!' . $dateFormat, $parts[1], $timezone);
            if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
                continue;
            }

            if ($weekdayFormat === 'l, ') {
                $date = $this->resolveRfc850Year($date);
            }

            $formatted = $date->format($weekdayFormat . $dateFormat);
            if ($weekdayFormat === 'D ') {
                $day = str_pad($date->format('j'), 2, ' ', STR_PAD_LEFT);
                $formatted = $date->format('D M ') . $day . $date->format(' H:i:s Y');
            }

            if ($formatted === $value) {
                return $date->getTimestamp();
            }
        }

        return null;
    }

    private function resolveRfc850Year(DateTimeImmutable $date): DateTimeImmutable
    {
        // RFC 850: use the latest matching year no more than 50 years in the future.
        $limit = (new DateTimeImmutable('now', $date->getTimezone()))->modify('+50 years');
        $year = intdiv((int) $limit->format('Y'), 100) * 100 + (int) $date->format('y');
        $date = $date->setDate($year, (int) $date->format('m'), (int) $date->format('d'));

        return $date > $limit ? $date->modify('-100 years') : $date;
    }

    private function notFound(): ResponseInterface
    {
        return $this->responses->text('', HttpStatus::NOT_FOUND->value);
    }

    /**
     * @return Generator<int, string>
     */
    private function stream(string $path): Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return;
        }

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 65_536);
                if ($chunk === false || $chunk === '') {
                    break;
                }

                yield $chunk;
            }
        } finally {
            fclose($handle);
        }
    }
}
