# Product Wallet Allocation Plan

Last updated: 2026-10-19

## Objective

Provide a provider-neutral, package-owned seam for transferring an exact
minor-unit amount from a wallet to a Bavix Product. The caller owns the
business idempotency record; this package owns the safe integer transfer
primitive and standard metadata.

## Ownership

- `3neti/wallet` owns the Product transfer contract and Bavix adapter seam.
- `3neti/instruction` owns `InstructionItem` and its Product wallet.
- `3neti/x-change` owns quotes, commercial allocation policy, Pay Code
  liabilities, and the decision that a Product allocation is permitted.

## Implementation sequence

1. Expose `ProductWalletTransferContract` and its integer transfer runtime.
2. Require a positive minor-unit amount and non-empty idempotency key.
3. Put operation, idempotency, and amount metadata on every transfer.
4. Replace x-change's instruction `transferFloat()` path with this contract.
5. Add atomic, replay, reversal, and reconciliation coverage at the caller's
   commercial allocation boundary.
6. Keep Treasury positions authoritative for principal, provider cost, partner
   payable, and residual commercial revenue.

## Configuration

Production hosts should use the Bavix/3neti wallet configuration for integer
precision, Redis locking, controlled balance caching, and custom transaction
and transfer models. Wallet configuration does not define commercial routing.

## Compatibility

The existing x-change allocator remains the orchestration entry point. Its
float transfer is replaced by the package contract; public quote and Treasury
schemas remain unchanged.
