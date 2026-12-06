<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Treasury\Contracts;

interface TreasuryPositionWalletResolverContract
{
    /** Resolve the adapter-specific ledger for an existing Treasury position. */
    public function resolve(string $positionReference): object;
}
