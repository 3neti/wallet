<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Services;

use Bavix\Wallet\Interfaces\ProductInterface;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Models\Transfer;
use InvalidArgumentException;
use LBHurtado\Wallet\Contracts\ProductWalletTransferContract;

final readonly class ProductWalletTransferService implements ProductWalletTransferContract
{
    public function transfer(
        Wallet $source,
        ProductInterface $product,
        int $amountMinor,
        string $idempotencyKey,
        array $metadata = [],
    ): Transfer {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Product wallet transfers require a positive minor-unit amount.');
        }

        $idempotencyKey = trim($idempotencyKey);

        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Product wallet transfers require an idempotency key.');
        }

        return $source->transfer(
            $product,
            $amountMinor,
            array_merge($metadata, [
                'wallet_operation' => 'product_revenue_allocation',
                'idempotency_key' => $idempotencyKey,
                'amount_minor' => $amountMinor,
            ]),
        );
    }
}
