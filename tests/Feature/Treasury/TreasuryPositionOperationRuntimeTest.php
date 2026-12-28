<?php

declare(strict_types=1);

use Bavix\Wallet\Models\Transaction;
use Bavix\Wallet\Models\Transfer;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;
use LBHurtado\Wallet\Tests\Models\User;
use LBHurtado\Wallet\Treasury\Adapters\Bavix\BavixTreasuryPositionOperationRuntime;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryOpeningCutoverContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionOperationContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionProvisioningContract;
use LBHurtado\Wallet\Treasury\Contracts\TreasuryPositionReadModelContract;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionAllocationData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDefinitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionDerecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionPayoutRecoveryData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionRecognitionData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReleaseData;
use LBHurtado\Wallet\Treasury\Data\TreasuryPositionReservationData;
use LBHurtado\Wallet\Treasury\Enums\TreasuryCustodyMode;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionOperationType;
use LBHurtado\Wallet\Treasury\Enums\TreasuryPositionPurpose;
use LBHurtado\Wallet\Treasury\Exceptions\TreasuryInvariantViolation;
use LBHurtado\Wallet\Treasury\Exceptions\TreasuryOperationConflict;
use LBHurtado\Wallet\Treasury\Models\TreasuryPosition;
use LBHurtado\Wallet\Treasury\Models\TreasuryPositionOperation;

it('corrects a previously allocated pricing subsidy once using only institutional product revenue', function () {
    [$clearing, $client] = treasuryOperationPositions();
    $system = User::query()->findOrFail($clearing->principal_id);
    $revenue = app(TreasuryPositionProvisioningContract::class)->provision(
        $system,
        treasuryOperationPositionDefinition($system, TreasuryPositionPurpose::ProductRevenue),
    );
    $runtime = app(BavixTreasuryPositionOperationRuntime::class);
    $revenuePosition = TreasuryPosition::query()->where('position_reference', $revenue->positionReference)->sole();
    $revenueWallet = Wallet::query()->findOrFail($revenuePosition->internal_ledger_id);
    $revenueWallet->deposit(1115_60);
    $evidence = ['funding_order_reference' => 'fixture-order', 'approved_by' => 'fixture-operator'];
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'fixture-subsidy-recognition',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 450,
        currency: 'PHP',
        idempotencyKey: 'fixture-subsidy-recognition',
        externalReference: 'virtual-loss:public-auto-generate:fixture-order',
        metadata: $evidence,
    ));
    $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'fixture-subsidy-allocation',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 450,
        currency: 'PHP',
        idempotencyKey: 'fixture-subsidy-allocation',
        externalReference: 'fixture-subsidy-recognition',
        metadata: $evidence,
    ));
    $recognition = TreasuryPositionOperation::query()->where('operation_reference', 'fixture-subsidy-recognition')->sole();
    $allocation = TreasuryPositionOperation::query()->where('operation_reference', 'fixture-subsidy-allocation')->sole();
    $inventoryCount = DB::table('treasury_inventory_operations')->count();
    $transactionsBefore = Transaction::query()->count();

    expect(fn () => $runtime->correctPricingSubsidy($revenue->positionReference, $recognition->id, $allocation->id, ' '))
        ->toThrow(TreasuryInvariantViolation::class);
    expect(fn () => $runtime->correctPricingSubsidy($revenue->positionReference, $recognition->id, $recognition->id, 'approval'))
        ->toThrow(TreasuryInvariantViolation::class);
    expect(fn () => $runtime->correctPricingSubsidy($clearing->position_reference, $recognition->id, $allocation->id, 'approval'))
        ->toThrow(TreasuryInvariantViolation::class);
    expect(Transaction::query()->count())->toBe($transactionsBefore);

    $first = $runtime->correctPricingSubsidy($revenue->positionReference, $recognition->id, $allocation->id, 'approval');
    $replay = $runtime->correctPricingSubsidy($revenue->positionReference, $recognition->id, $allocation->id, 'approval');

    expect($replay->toArray())->toBe($first->toArray())
        ->and($first->amountMinor)->toBe(450)
        ->and($first->metadata['authorization_reference'])->toBe('approval')
        ->and($first->metadata['provider_inventory_changed'])->toBeFalse()
        ->and($revenueWallet->refresh()->getBalanceIntAttribute())->toBe(1111_10)
        ->and(Wallet::query()->findOrFail($client->internal_ledger_id)->getBalanceIntAttribute())->toBe(450)
        ->and(Transaction::query()->count())->toBe($transactionsBefore + 1)
        ->and(DB::table('treasury_inventory_operations')->count())->toBe($inventoryCount);
    expect(fn () => $runtime->correctPricingSubsidy($revenue->positionReference, $recognition->id, $allocation->id, 'different-approval'))
        ->toThrow(TreasuryOperationConflict::class);
});

it('recognizes provider funds into clearing and allocates them once to client funds', function () {
    [$clearing, $client] = treasuryOperationPositions();
    $runtime = app(TreasuryPositionOperationContract::class);
    $transactionsBefore = Transaction::query()->count();
    $transfersBefore = Transfer::query()->count();
    $recognition = new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:txn-123',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 2_000_000_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:txn-123',
        externalReference: 'netbank:txn-123',
        metadata: ['evidence_reference' => 'provider-observation:123'],
    );
    $allocation = new TreasuryPositionAllocationData(
        operationReference: 'position-allocation:provider:txn-123',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 2_000_000_00,
        currency: 'PHP',
        idempotencyKey: 'position-allocation-key:provider:txn-123',
        externalReference: $recognition->operationReference,
        metadata: ['allocation_reason' => 'verified_account_funding'],
    );

    $firstRecognition = $runtime->recognize($recognition);
    $firstAllocation = $runtime->allocate($allocation);
    $secondRecognition = $runtime->recognize($recognition);
    $secondAllocation = $runtime->allocate($allocation);
    $clearing->refresh();
    $client->refresh();
    $clearingLedger = Wallet::query()
        ->findOrFail($clearing->internal_ledger_id);
    $clientLedger = Wallet::query()
        ->findOrFail($client->internal_ledger_id);

    expect($firstRecognition->destinationTransactionId)->not->toBeNull()
        ->and($secondRecognition->toArray())->toBe($firstRecognition->toArray())
        ->and($firstAllocation->destinationTransactionId)->not->toBeNull()
        ->and($secondAllocation->toArray())->toBe($firstAllocation->toArray())
        ->and($clearingLedger->getBalanceIntAttribute())->toBe(0)
        ->and($clientLedger->getBalanceIntAttribute())->toBe(2_000_000_00)
        ->and(TreasuryPositionOperation::query()->count())->toBe(2)
        ->and(app(TreasuryPositionReadModelContract::class)
            ->operationExists($firstRecognition->operationReference))->toBeTrue()
        ->and(app(TreasuryPositionReadModelContract::class)
            ->operationExists('position-operation:missing'))->toBeFalse()
        ->and(Transaction::query()->count())->toBe($transactionsBefore + 3)
        ->and(Transfer::query()->count())->toBe($transfersBefore + 1);
});

it('recognizes an opening balance into unattributed funds and allocates it to client funds', function () {
    [$unattributed, $client] = treasuryOperationPositions(
        TreasuryPositionPurpose::LegacyUnattributed,
    );
    $runtime = app(TreasuryPositionOperationContract::class);
    $recognition = $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'opening-position-recognition:provider:snapshot-1',
        destinationPositionReference: $unattributed->position_reference,
        amountMinor: 1_000_000_00,
        currency: 'PHP',
        idempotencyKey: 'opening-position-recognition-key:provider:snapshot-1',
        externalReference: 'provider-balance:snapshot-1',
    ));
    $allocation = $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'legacy-position-allocation:provider:account-1',
        sourcePositionReference: $unattributed->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 250_000_00,
        currency: 'PHP',
        idempotencyKey: 'legacy-position-allocation-key:provider:account-1',
        externalReference: $recognition->operationReference,
    ));
    $unattributedLedger = Wallet::query()->findOrFail($unattributed->internal_ledger_id);
    $clientLedger = Wallet::query()->findOrFail($client->internal_ledger_id);

    expect($allocation->transferUuid)->not->toBeNull()
        ->and($unattributedLedger->getBalanceIntAttribute())->toBe(750_000_00)
        ->and($clientLedger->getBalanceIntAttribute())->toBe(250_000_00);
});

it('classifies reconciled liquidity as institution owned and grants it to client funds exactly once', function () {
    [$clearing, $client] = treasuryOperationPositions();
    $system = $clearing->principal;
    $runtime = app(TreasuryPositionOperationContract::class);
    $institutionOwnedData = app(TreasuryPositionProvisioningContract::class)->provision(
        $system,
        treasuryOperationPositionDefinition(
            principal: $system,
            purpose: TreasuryPositionPurpose::InstitutionOwnedFunds,
        ),
    );
    $institutionOwned = TreasuryPosition::query()
        ->where('position_reference', $institutionOwnedData->positionReference)
        ->sole();
    $recognition = $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'institution-funds:recognition:statement-1',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 10_000_00,
        currency: 'PHP',
        idempotencyKey: 'institution-funds:recognition-key:statement-1',
        externalReference: 'provider-statement:statement-1',
    ));
    $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'institution-funds:classification:statement-1',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $institutionOwned->position_reference,
        amountMinor: 10_000_00,
        currency: 'PHP',
        idempotencyKey: 'institution-funds:classification-key:statement-1',
        externalReference: $recognition->operationReference,
    ));
    $grant = new TreasuryPositionAllocationData(
        operationReference: 'account-grant:GRANT-001',
        sourcePositionReference: $institutionOwned->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 1_000_00,
        currency: 'PHP',
        idempotencyKey: 'account-grant-key:GRANT-001',
        externalReference: 'grant-approval:GRANT-001',
    );

    $first = $runtime->allocate($grant);
    $replay = $runtime->allocate($grant);

    expect($replay->toArray())->toBe($first->toArray())
        ->and(Wallet::query()->findOrFail($institutionOwned->internal_ledger_id)->getBalanceIntAttribute())->toBe(9_000_00)
        ->and(Wallet::query()->findOrFail($client->internal_ledger_id)->getBalanceIntAttribute())->toBe(1_000_00);
});

it('capitalizes opening funds and reserves Account Funding without using Client Funds', function () {
    [$unattributed] = treasuryOperationPositions(
        TreasuryPositionPurpose::LegacyUnattributed,
    );
    $system = $unattributed->principal;
    $runtime = app(TreasuryPositionOperationContract::class);
    $provisioning = app(TreasuryPositionProvisioningContract::class);
    $fundingReserve = $provisioning->provision(
        $system,
        treasuryOperationPositionDefinition(
            principal: $system,
            purpose: TreasuryPositionPurpose::AccountFundingReserve,
        ),
    );
    $payCodeReserve = $provisioning->provision(
        $system,
        treasuryOperationPositionDefinition(
            principal: $system,
            purpose: TreasuryPositionPurpose::PayCodeReserve,
        ),
    );
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'opening-position-recognition:provider:system-capital',
        destinationPositionReference: $unattributed->position_reference,
        amountMinor: 100_000_00,
        currency: 'PHP',
        idempotencyKey: 'opening-position-recognition-key:provider:system-capital',
        externalReference: 'provider-balance:system-capital',
    ));
    $capitalization = new TreasuryPositionAllocationData(
        operationReference: 'opening-system-capitalization:netbank-primary',
        sourcePositionReference: $unattributed->position_reference,
        destinationPositionReference: $fundingReserve->positionReference,
        amountMinor: 100_000_00,
        currency: 'PHP',
        idempotencyKey: 'opening-system-capitalization-key:netbank-primary',
        externalReference: 'authorization:deployment-001',
    );
    $reservation = new TreasuryPositionReservationData(
        operationReference: 'account-funding-reservation:pay-code:FUND-0001',
        sourcePositionReference: $fundingReserve->positionReference,
        destinationPositionReference: $payCodeReserve->positionReference,
        amountMinor: 25_000_00,
        currency: 'PHP',
        idempotencyKey: 'account-funding-reservation-key:pay-code:FUND-0001',
        externalReference: 'pay-code:FUND-0001',
    );

    $firstCapitalization = $runtime->allocate($capitalization);
    $secondCapitalization = $runtime->allocate($capitalization);
    $firstReservation = $runtime->reserveAccountFunding($reservation);
    $secondReservation = $runtime->reserveAccountFunding($reservation);
    $unattributedLedger = Wallet::query()
        ->findOrFail($unattributed->internal_ledger_id);
    $fundingReserveLedger = Wallet::query()
        ->findOrFail(
            TreasuryPosition::query()
                ->where('position_reference', $fundingReserve->positionReference)
                ->value('internal_ledger_id'),
        );
    $payCodeReserveLedger = Wallet::query()
        ->findOrFail(
            TreasuryPosition::query()
                ->where('position_reference', $payCodeReserve->positionReference)
                ->value('internal_ledger_id'),
        );

    expect($secondCapitalization->toArray())
        ->toBe($firstCapitalization->toArray())
        ->and($secondReservation->toArray())
        ->toBe($firstReservation->toArray())
        ->and($unattributedLedger->getBalanceIntAttribute())->toBe(0)
        ->and($fundingReserveLedger->getBalanceIntAttribute())->toBe(75_000_00)
        ->and($payCodeReserveLedger->getBalanceIntAttribute())->toBe(25_000_00);
});

it('reserves releases and derecognizes Pay Code funds exactly once', function () {
    [$clearing, $client] = treasuryOperationPositions();
    $runtime = app(TreasuryPositionOperationContract::class);
    $clientOwner = $client->principal;
    $reserveData = app(TreasuryPositionProvisioningContract::class)->provision(
        $clientOwner,
        treasuryOperationPositionDefinition(
            principal: $clientOwner,
            purpose: TreasuryPositionPurpose::PayCodeReserve,
        ),
    );
    $reserve = TreasuryPosition::query()
        ->where('position_reference', $reserveData->positionReference)
        ->sole();
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:pay-code-funds',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 50_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:pay-code-funds',
        externalReference: 'netbank:pay-code-funds',
    ));
    $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'position-allocation:provider:pay-code-funds',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 50_00,
        currency: 'PHP',
        idempotencyKey: 'position-allocation-key:provider:pay-code-funds',
        externalReference: 'position-recognition:provider:pay-code-funds',
    ));
    $reservation = new TreasuryPositionReservationData(
        operationReference: 'position-reservation:pay-code:TEST-0001',
        sourcePositionReference: $client->position_reference,
        destinationPositionReference: $reserve->position_reference,
        amountMinor: 12_50,
        currency: 'PHP',
        idempotencyKey: 'position-reservation-key:pay-code:TEST-0001',
        externalReference: 'pay-code:TEST-0001',
        metadata: [
            'pay_code_id' => 42,
            'pay_code' => 'FUND-SECRET',
            'nested' => [
                'inspection_token' => 'inspection-secret',
            ],
        ],
    );
    $release = new TreasuryPositionReleaseData(
        operationReference: 'position-release:pay-code:TEST-0001:partial',
        sourcePositionReference: $reserve->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 2_50,
        currency: 'PHP',
        idempotencyKey: 'position-release-key:pay-code:TEST-0001:partial',
        externalReference: $reservation->operationReference,
    );
    $derecognition = new TreasuryPositionDerecognitionData(
        operationReference: 'position-derecognition:pay-code:TEST-0001',
        sourcePositionReference: $reserve->position_reference,
        amountMinor: 10_00,
        currency: 'PHP',
        idempotencyKey: 'position-derecognition-key:pay-code:TEST-0001',
        externalReference: 'netbank:payout:123',
    );

    $firstReservation = $runtime->reserve($reservation);
    $secondReservation = $runtime->reserve($reservation);
    $firstRelease = $runtime->release($release);
    $secondRelease = $runtime->release($release);
    $firstDerecognition = $runtime->derecognize($derecognition);
    $secondDerecognition = $runtime->derecognize($derecognition);
    $clientLedger = Wallet::query()->findOrFail($client->internal_ledger_id);
    $reserveLedger = Wallet::query()->findOrFail($reserve->internal_ledger_id);

    expect($secondReservation->toArray())->toBe($firstReservation->toArray())
        ->and($secondRelease->toArray())->toBe($firstRelease->toArray())
        ->and($secondDerecognition->toArray())->toBe($firstDerecognition->toArray())
        ->and($clientLedger->getBalanceIntAttribute())->toBe(40_00)
        ->and($reserveLedger->getBalanceIntAttribute())->toBe(0)
        ->and(TreasuryPositionOperation::query()->count())->toBe(5)
        ->and(TreasuryPositionOperation::query()
            ->where(
                'operation_reference',
                $reservation->operationReference,
            )
            ->sole()
            ->metadata)
        ->toBe([
            'pay_code_id' => 42,
            'nested' => [],
        ])
        ->and(Transaction::query()
            ->whereIn('id', [
                $firstReservation->sourceTransactionId,
                $firstReservation->destinationTransactionId,
            ])
            ->get()
            ->every(
                static fn (Transaction $transaction): bool => ! str_contains(
                    json_encode(
                        $transaction->meta,
                        JSON_THROW_ON_ERROR,
                    ),
                    'FUND-SECRET',
                ),
            ))->toBeTrue();
});

it('holds rejected payout principal and releases it exactly once', function () {
    [$clearing, $client] = treasuryOperationPositions();
    $runtime = app(TreasuryPositionOperationContract::class);
    $provisioning = app(TreasuryPositionProvisioningContract::class);
    $principal = $client->principal;
    $reserveData = $provisioning->provision(
        $principal,
        treasuryOperationPositionDefinition(
            principal: $principal,
            purpose: TreasuryPositionPurpose::PayCodeReserve,
        ),
    );
    $payableData = $provisioning->provision(
        $principal,
        treasuryOperationPositionDefinition(
            principal: $principal,
            purpose: TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ),
    );
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:payout-recovery',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 10_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:payout-recovery',
        externalReference: 'netbank:payout-recovery',
    ));
    $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'position-allocation:provider:payout-recovery',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 10_00,
        currency: 'PHP',
        idempotencyKey: 'position-allocation-key:provider:payout-recovery',
        externalReference: 'position-recognition:provider:payout-recovery',
    ));
    $runtime->reserve(new TreasuryPositionReservationData(
        operationReference: 'position-reservation:pay-code:RECOVERY-1',
        sourcePositionReference: $client->position_reference,
        destinationPositionReference: $reserveData->positionReference,
        amountMinor: 10_00,
        currency: 'PHP',
        idempotencyKey: 'position-reservation-key:pay-code:RECOVERY-1',
        externalReference: 'pay-code:RECOVERY-1',
    ));
    $hold = new TreasuryPositionPayoutRecoveryData(
        operationReference: 'payout-recovery-hold:pay-code:RECOVERY-1',
        sourcePositionReference: $reserveData->positionReference,
        destinationPositionReference: $payableData->positionReference,
        amountMinor: 10_00,
        currency: 'PHP',
        idempotencyKey: 'payout-recovery-hold-key:pay-code:RECOVERY-1',
        externalReference: 'netbank:rejected:RECOVERY-1',
    );
    $release = new TreasuryPositionPayoutRecoveryData(
        operationReference: 'payout-recovery-release:pay-code:RECOVERY-1',
        sourcePositionReference: $payableData->positionReference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 10_00,
        currency: 'PHP',
        idempotencyKey: 'payout-recovery-release-key:pay-code:RECOVERY-1',
        externalReference: 'authorization:return:RECOVERY-1',
    );

    $firstHold = $runtime->holdPayoutRecovery($hold);
    $secondHold = $runtime->holdPayoutRecovery($hold);
    $firstRelease = $runtime->releasePayoutRecovery($release);
    $secondRelease = $runtime->releasePayoutRecovery($release);
    $clientLedger = Wallet::query()->findOrFail($client->internal_ledger_id);
    $reserveLedger = Wallet::query()->findOrFail(
        TreasuryPosition::query()
            ->where('position_reference', $reserveData->positionReference)
            ->value('internal_ledger_id'),
    );
    $payableLedger = Wallet::query()->findOrFail(
        TreasuryPosition::query()
            ->where('position_reference', $payableData->positionReference)
            ->value('internal_ledger_id'),
    );

    expect($secondHold->toArray())->toBe($firstHold->toArray())
        ->and($secondRelease->toArray())->toBe($firstRelease->toArray())
        ->and($clientLedger->getBalanceIntAttribute())->toBe(10_00)
        ->and($reserveLedger->getBalanceIntAttribute())->toBe(0)
        ->and($payableLedger->getBalanceIntAttribute())->toBe(0)
        ->and(TreasuryPositionOperation::query()
            ->where('operation_type', TreasuryPositionOperationType::PayoutRecoveryHold)
            ->count())->toBe(1)
        ->and(TreasuryPositionOperation::query()
            ->where('operation_type', TreasuryPositionOperationType::PayoutRecoveryRelease)
            ->count())->toBe(1);
});

it('derecognizes rejected payout principal only from its beneficiary payable', function () {
    [$clearing, $client] = treasuryOperationPositions();
    $runtime = app(TreasuryPositionOperationContract::class);
    $provisioning = app(TreasuryPositionProvisioningContract::class);
    $principal = $client->principal;
    $reserveData = $provisioning->provision(
        $principal,
        treasuryOperationPositionDefinition(
            principal: $principal,
            purpose: TreasuryPositionPurpose::PayCodeReserve,
        ),
    );
    $payableData = $provisioning->provision(
        $principal,
        treasuryOperationPositionDefinition(
            principal: $principal,
            purpose: TreasuryPositionPurpose::BeneficiaryPayoutPayable,
        ),
    );
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:payout-retry',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 12_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:payout-retry',
        externalReference: 'netbank:payout-retry',
    ));
    $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'position-allocation:provider:payout-retry',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->position_reference,
        amountMinor: 12_00,
        currency: 'PHP',
        idempotencyKey: 'position-allocation-key:provider:payout-retry',
        externalReference: 'position-recognition:provider:payout-retry',
    ));
    $runtime->reserve(new TreasuryPositionReservationData(
        operationReference: 'position-reservation:pay-code:RECOVERY-2',
        sourcePositionReference: $client->position_reference,
        destinationPositionReference: $reserveData->positionReference,
        amountMinor: 12_00,
        currency: 'PHP',
        idempotencyKey: 'position-reservation-key:pay-code:RECOVERY-2',
        externalReference: 'pay-code:RECOVERY-2',
    ));
    $runtime->holdPayoutRecovery(new TreasuryPositionPayoutRecoveryData(
        operationReference: 'payout-recovery-hold:pay-code:RECOVERY-2',
        sourcePositionReference: $reserveData->positionReference,
        destinationPositionReference: $payableData->positionReference,
        amountMinor: 12_00,
        currency: 'PHP',
        idempotencyKey: 'payout-recovery-hold-key:pay-code:RECOVERY-2',
        externalReference: 'netbank:rejected:RECOVERY-2',
    ));
    $derecognition = new TreasuryPositionDerecognitionData(
        operationReference: 'position-derecognition:payout-recovery:RECOVERY-2',
        sourcePositionReference: $payableData->positionReference,
        amountMinor: 12_00,
        currency: 'PHP',
        idempotencyKey: 'position-derecognition-key:payout-recovery:RECOVERY-2',
        externalReference: 'netbank:settled:RECOVERY-2-R1',
    );

    $first = $runtime->derecognize($derecognition);
    $second = $runtime->derecognize($derecognition);
    $payableLedger = Wallet::query()->findOrFail(
        TreasuryPosition::query()
            ->where('position_reference', $payableData->positionReference)
            ->value('internal_ledger_id'),
    );

    expect($second->toArray())->toBe($first->toArray())
        ->and($payableLedger->getBalanceIntAttribute())->toBe(0);
});

it('derecognizes legacy unattributed funds without permitting client funds write-downs', function () {
    [$unattributed, $client] = treasuryOperationPositions(
        TreasuryPositionPurpose::LegacyUnattributed,
    );
    $runtime = app(TreasuryPositionOperationContract::class);
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'opening-position-recognition:provider:snapshot-write-down',
        destinationPositionReference: $unattributed->position_reference,
        amountMinor: 100_00,
        currency: 'PHP',
        idempotencyKey: 'opening-position-recognition-key:provider:snapshot-write-down',
        externalReference: 'provider-balance:snapshot-write-down',
    ));
    $derecognition = new TreasuryPositionDerecognitionData(
        operationReference: 'position-derecognition:legacy-unattributed:provider-outflow',
        sourcePositionReference: $unattributed->position_reference,
        amountMinor: 45_00,
        currency: 'PHP',
        idempotencyKey: 'position-derecognition-key:legacy-unattributed:provider-outflow',
        externalReference: 'netbank:provider-outflow',
    );

    $first = $runtime->derecognize($derecognition);
    $second = $runtime->derecognize($derecognition);
    $unattributedLedger = Wallet::query()
        ->findOrFail($unattributed->internal_ledger_id);

    expect($second->toArray())->toBe($first->toArray())
        ->and($unattributedLedger->getBalanceIntAttribute())->toBe(55_00)
        ->and(fn () => $runtime->derecognize(
            new TreasuryPositionDerecognitionData(
                operationReference: 'position-derecognition:client-funds:forbidden',
                sourcePositionReference: $client->position_reference,
                amountMinor: 1_00,
                currency: 'PHP',
                idempotencyKey: 'position-derecognition-key:client-funds:forbidden',
                externalReference: 'operator:forbidden',
            ),
        ))->toThrow(
            TreasuryInvariantViolation::class,
            'not eligible for this operation',
        );
});

it('rejects allocations across provider connections', function () {
    [$clearing] = treasuryOperationPositions();
    $clientOwner = User::factory()->create();
    $client = app(TreasuryPositionProvisioningContract::class)->provision(
        $clientOwner,
        treasuryOperationPositionDefinition(
            principal: $clientOwner,
            purpose: TreasuryPositionPurpose::ClientFunds,
            provider: 'future_emi',
            connection: 'future-primary',
            resource: 'resource:future:primary:php',
        ),
    );
    $runtime = app(TreasuryPositionOperationContract::class);
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:txn-456',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 100_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:txn-456',
        externalReference: 'netbank:txn-456',
    ));

    expect(fn () => $runtime->allocate(new TreasuryPositionAllocationData(
        operationReference: 'position-allocation:provider:txn-456',
        sourcePositionReference: $clearing->position_reference,
        destinationPositionReference: $client->positionReference,
        amountMinor: 100_00,
        currency: 'PHP',
        idempotencyKey: 'position-allocation-key:provider:txn-456',
        externalReference: 'position-recognition:provider:txn-456',
    )))->toThrow(
        TreasuryInvariantViolation::class,
        'must share one provider connection and Settlement Resource',
    );
});

it('rejects idempotency reuse with changed monetary input', function () {
    [$clearing] = treasuryOperationPositions();
    $runtime = app(TreasuryPositionOperationContract::class);
    $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:txn-789',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 100_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:txn-789',
        externalReference: 'netbank:txn-789',
    ));

    expect(fn () => $runtime->recognize(new TreasuryPositionRecognitionData(
        operationReference: 'position-recognition:provider:txn-789',
        destinationPositionReference: $clearing->position_reference,
        amountMinor: 101_00,
        currency: 'PHP',
        idempotencyKey: 'position-recognition-key:provider:txn-789',
        externalReference: 'netbank:txn-789',
    )))->toThrow(TreasuryOperationConflict::class, 'different input');
});

/**
 * @return array{TreasuryPosition, TreasuryPosition}
 */
function treasuryOperationPositions(
    TreasuryPositionPurpose $sourcePurpose = TreasuryPositionPurpose::TreasuryClearing,
): array {
    $system = User::factory()->create();
    $client = User::factory()->create();
    $runtime = app(TreasuryPositionProvisioningContract::class);
    $clearingData = $runtime->provision(
        $system,
        treasuryOperationPositionDefinition(
            principal: $system,
            purpose: $sourcePurpose,
        ),
    );
    $clientData = $runtime->provision(
        $client,
        treasuryOperationPositionDefinition(
            principal: $client,
            purpose: TreasuryPositionPurpose::ClientFunds,
        ),
    );

    return [
        TreasuryPosition::query()
            ->where('position_reference', $clearingData->positionReference)
            ->sole(),
        TreasuryPosition::query()
            ->where('position_reference', $clientData->positionReference)
            ->sole(),
    ];
}

function treasuryOperationPositionDefinition(
    User $principal,
    TreasuryPositionPurpose $purpose,
    string $provider = 'netbank',
    string $connection = 'primary',
    string $resource = 'resource:netbank:primary:php',
): TreasuryPositionDefinitionData {
    $scope = hash('sha256', implode('|', [
        $principal->getKey(),
        $provider,
        $connection,
        $purpose->value,
    ]));
    $positionReference = 'position:operation-test:'.substr($scope, 0, 32);

    return new TreasuryPositionDefinitionData(
        positionReference: $positionReference,
        principalReference: 'principal:user:'.$principal->getKey(),
        mandateReference: 'mandate:operation-test:'.substr($scope, 0, 32),
        settlementResourceReference: $resource,
        settlementResourceType: 'provider_deposit_account',
        provider: $provider,
        connectionReference: $connection,
        currency: 'PHP',
        decimalPlaces: 2,
        purpose: $purpose,
        custodyMode: TreasuryCustodyMode::ProviderProjection,
        legalProfile: 'treasury-settlement-ph-v1',
        legalProfileVersion: '2026-07-24.1',
        idempotencyKey: 'position-registration:operation-test:'.substr($scope, 0, 32),
        reconciliationReference: "reconciliation:{$provider}:{$connection}",
    );
}

it('requires an approved cutover transaction and protects outstanding reserve positions', function () {
    [$reserve, $client] = treasuryOperationPositions(TreasuryPositionPurpose::PayCodeReserve);
    $runtime = app(TreasuryOpeningCutoverContract::class);
    $proof = ['opening_approval' => str_repeat('a', 64), 'disposition_evidence' => 'reviewed-client-opening'];
    $credit = new TreasuryPositionRecognitionData(
        'fixture-approved-opening', $client->position_reference, 100, 'PHP', 'fixture-approved-opening',
        'fixture-review', metadata: $proof,
    );
    $unapproved = new TreasuryPositionRecognitionData(
        'fixture-unapproved-opening', $client->position_reference, 100, 'PHP',
        'fixture-unapproved-opening', 'fixture-review',
    );
    expect(fn () => $runtime->creditOpeningPosition($unapproved))
        ->toThrow(TreasuryInvariantViolation::class, 'reviewed digest');
    DB::transaction(function () use ($runtime, $credit, $reserve, $proof): void {
        expect($runtime->creditOpeningPosition($credit)->amountMinor)->toBe(100);
        expect(fn () => $runtime->debitOpeningPosition(new TreasuryPositionDerecognitionData(
            'fixture-protected-opening', $reserve->position_reference, 100, 'PHP',
            'fixture-protected-opening', 'fixture-review', metadata: $proof,
        )))->toThrow(TreasuryInvariantViolation::class);
    });
    expect(Wallet::query()->findOrFail($client->internal_ledger_id)->getBalanceIntAttribute())->toBe(100);
});

it('closes only the exact system royalty balance and supports rollback and replay', function () {
    [$royalty] = treasuryOperationPositions(TreasuryPositionPurpose::RoyaltyPayable);
    $royalty->forceFill(['position_reference' => 'position:system:netbank:primary:php:royalty-payable'])->save();
    $ledger = Wallet::query()->findOrFail($royalty->internal_ledger_id);
    $ledger->deposit(56120);
    $runtime = app(TreasuryOpeningCutoverContract::class);
    $debit = fn (int $amount, string $principal) => new TreasuryPositionDerecognitionData(
        'fixture-royalty-closure', $royalty->position_reference, $amount, 'PHP',
        'fixture-royalty-closure', 'fixture-cutover',
        metadata: [
            'opening_approval' => str_repeat('b', 64),
            'disposition_evidence' => 'fixture-royalty-approval',
            'opening_disposition' => 'system_royalty_closure',
            'expected_principal_reference' => $principal,
        ],
    );
    $closure = $debit(56120, $royalty->principal_reference);

    expect(fn () => DB::transaction(fn () => $runtime->debitOpeningPosition($debit(56119, $royalty->principal_reference))))
        ->toThrow(TreasuryInvariantViolation::class, 'full balance');
    expect(fn () => DB::transaction(fn () => $runtime->debitOpeningPosition($debit(56120, 'wrong-owner'))))
        ->toThrow(TreasuryInvariantViolation::class, 'recorded principal');

    expect(fn () => DB::transaction(function () use ($runtime, $closure): void {
        $runtime->debitOpeningPosition($closure);
        throw new RuntimeException('fixture rollback');
    }))->toThrow(RuntimeException::class, 'fixture rollback');
    expect((int) $ledger->fresh()->getAvailableBalanceAttribute())->toBe(56120)
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'fixture-royalty-closure')->exists())->toBeFalse();

    // The test harness keeps an outer transaction open, so Bavix does not purge on this savepoint rollback.
    app(\Bavix\Wallet\Services\RegulatorServiceInterface::class)->purge();
    app(\Bavix\Wallet\Services\RegulatorServiceInterface::class)->forget($ledger);
    $ledger->refreshBalance();

    DB::transaction(function () use ($runtime, $closure): void {
        expect($runtime->debitOpeningPosition($closure)->amountMinor)->toBe(56120)
            ->and($runtime->debitOpeningPosition($closure)->amountMinor)->toBe(56120);
    });
    expect((int) $ledger->fresh()->getBalanceIntAttribute())->toBe(0)
        ->and(TreasuryPositionOperation::query()->where('operation_reference', 'fixture-royalty-closure')->count())->toBe(1);
});
