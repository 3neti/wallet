<?php

declare(strict_types=1);

use LBHurtado\Wallet\Treasury\Adapters\Bavix\BavixTreasuryPositionWalletResolver;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionWalletResolverContract;

it('implements the package treasury position wallet resolver contract', function (): void {
    expect(is_a(BavixTreasuryPositionWalletResolver::class, TreasuryPositionWalletResolverContract::class, true))
        ->toBeTrue();
});
