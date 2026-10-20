<?php

use Bavix\Wallet\Interfaces\ProductInterface;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Models\Transfer;
use LBHurtado\Wallet\Services\ProductWalletTransferService;

it('transfers the exact minor-unit amount to a Product wallet', function (): void {
    $source = Mockery::mock(Wallet::class);
    $product = Mockery::mock(ProductInterface::class);
    $transfer = Mockery::mock(Transfer::class);

    $source->shouldReceive('transfer')
        ->once()
        ->with(
            $product,
            537,
            Mockery::on(fn (array $metadata): bool => $metadata === [
                'reason' => 'pay_code_issuance',
                'wallet_operation' => 'product_revenue_allocation',
                'idempotency_key' => 'sale:1:signature',
                'amount_minor' => 537,
            ]),
        )
        ->andReturn($transfer);

    expect((new ProductWalletTransferService)->transfer(
        source: $source,
        product: $product,
        amountMinor: 537,
        idempotencyKey: 'sale:1:signature',
        metadata: ['reason' => 'pay_code_issuance'],
    ))->toBe($transfer);
});

it('rejects non-positive amounts and missing idempotency keys', function (): void {
    $service = new ProductWalletTransferService;
    $source = Mockery::mock(Wallet::class);
    $product = Mockery::mock(ProductInterface::class);

    expect(fn () => $service->transfer($source, $product, 0, 'key'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $service->transfer($source, $product, 1, '  '))
        ->toThrow(InvalidArgumentException::class);
});
