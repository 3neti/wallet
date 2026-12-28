<?php

declare(strict_types=1);

namespace LBHurtado\Wallet\Treasury\Contracts;

use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDerecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionRecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReleaseData;

interface TreasuryOpeningCutoverContract
{
    public function reverseAccountFundingReservation(string $reservationReference, string $approval): TreasuryPositionReleaseData;

    public function creditOpeningPosition(TreasuryPositionRecognitionData $credit): TreasuryPositionRecognitionData;

    public function debitOpeningPosition(TreasuryPositionDerecognitionData $debit): TreasuryPositionDerecognitionData;
}
