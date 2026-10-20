# Product Wallet Allocation Compass

Last updated: 2026-10-19

## North Star

Product wallets provide a detailed revenue subledger while Treasury remains
the authority for liabilities, commercial waterfall allocations, and provider
reconciliation.

## Current position

The package now exposes a generic integer-minor-unit Product transfer contract
and runtime. It does not know x-change, voucher, pricing, or instruction
models. Durable idempotency remains with the caller's commercial allocation
record.

## Settled decisions

1. Product transfers use integer minor units only.
2. Every transfer requires an idempotency key.
3. Pay Code principal never enters a Product wallet.
4. Product wallet collection targets the configured revenue destination.
5. Treasury remains authoritative for commercial and liability accounting.
6. Bavix-specific behavior is confined to the wallet adapter/runtime boundary.

## Invariants

- Amounts are positive minor-unit integers.
- A Product transfer is never inferred from a display amount.
- The caller must persist and reconcile the idempotency key.
- Product allocation cannot replace Pay Code Reserve accounting.
- Wallet metadata is sanitized according to package configuration.

## Next gate

Add x-change commercial allocation bridge coverage proving quote conservation,
principal separation, duplicate replay behavior, reversal behavior, and
Treasury/Product reconciliation before enabling the bridge for billable public
issuance.
