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

namespace Lemonade\Image;

use Lemonade\Framework\Container\ContainerBuilderInterface;
use Lemonade\Framework\Core\ServiceProviderInterface;
use Lemonade\Image\Http\Controller\ImageController;

/**
 * Registers image delivery services; consuming applications register their own variants
 */
final readonly class ImagePackageServiceProvider implements ServiceProviderInterface
{
    /**
     * Registers the shared variant registry and request-scoped image controller
     */
    public function register(ContainerBuilderInterface $container): void
    {
        $container->singleton(ImageVariantRegistry::class, ImageVariantRegistry::class);
        $container->scoped(ImageController::class, ImageController::class);
    }
}
