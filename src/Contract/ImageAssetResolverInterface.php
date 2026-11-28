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

namespace Lemonade\Image\Contract;

use Lemonade\Framework\Image\Value\ImageAsset;

/**
 * Resolves global file IDs to Framework image assets without coupling delivery to persistence
 */
interface ImageAssetResolverInterface
{
    /**
     * Returns an available image asset or null when the file cannot be delivered
     */
    public function resolve(int $fileId): ?ImageAsset;
}
