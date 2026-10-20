<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Treasury\Adapters\Bavix;

use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Services\WalletServiceInterface;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionWalletResolverContract;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use RuntimeException;

final readonly class BavixTreasuryPositionWalletResolver implements TreasuryPositionWalletResolverContract
{
    public function __construct(
        private WalletServiceInterface $ledgers,
    ) {}

    public function resolve(string $positionReference): Wallet
    {
        $position = TreasuryPosition::query()
            ->where('position_reference', trim($positionReference))
            ->first();

        if ($position === null || $position->internal_ledger_id === null) {
            throw new RuntimeException("Treasury Position [{$positionReference}] is unavailable.");
        }

        $wallet = $this->ledgers->getById((int) $position->internal_ledger_id);

        if (! $wallet instanceof Wallet) {
            throw new RuntimeException("Treasury Position [{$positionReference}] is not a wallet.");
        }

        return $wallet;
    }
}
