<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Treasury\Contracts;

use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReservationData;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;

interface TreasuryRevenueSweepContract
{
    public function holdRevenueSweep(TreasuryPositionReservationData $movement): TreasuryPositionOperation;

    public function settleRevenueSweep(TreasuryPositionReservationData $movement): TreasuryPositionOperation;
}
