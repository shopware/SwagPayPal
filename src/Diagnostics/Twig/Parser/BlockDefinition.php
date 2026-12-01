<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Twig\Parser;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
final class BlockDefinition extends Struct
{
    /**
     * @param array<string, ParentCall> $renderedBlocks blocks the body renders, nested or by `block()`, mapped to whether every branch renders it or calls `parent()`
     */
    public function __construct(
        public readonly string $name,
        public readonly int $line,
        public readonly ?string $parentBlock,
        public readonly ParentCall $parentCall,
        public readonly array $renderedBlocks,
    ) {
    }
}
