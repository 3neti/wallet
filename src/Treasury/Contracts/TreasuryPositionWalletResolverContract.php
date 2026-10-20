<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Treasury\Contracts;

use Bavix\Wallet\Interfaces\Wallet;

interface TreasuryPositionWalletResolverContract
{
    public function resolve(string $positionReference): Wallet;
}
