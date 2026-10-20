<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Contracts;

use Bavix\Wallet\Interfaces\ProductInterface;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Models\Transfer;

interface ProductWalletTransferContract
{
    /**
     * Transfer an exact minor-unit amount from a source wallet to a Product.
     *
     * Idempotency is owned by the caller's durable business record. The key
     * is included in transfer metadata for reconciliation.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function transfer(
        Wallet $source,
        ProductInterface $product,
        int $amountMinor,
        string $idempotencyKey,
        array $metadata = [],
    ): Transfer;
}
