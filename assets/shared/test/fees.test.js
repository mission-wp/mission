/* eslint-env jest */

/**
 * Tests for the shared fee and tip calculation utilities.
 */
import {
  calculateFee,
  calculateTip,
  defaultFixedFee,
  getTipTier,
  maxFixedFee,
  PLATFORM_FEE_RATE,
} from '../fees';

// ── defaultFixedFee ──

describe( 'defaultFixedFee', () => {
  it( 'returns 30 minor units for two-decimal currencies', () => {
    expect( defaultFixedFee( 'USD' ) ).toBe( 30 );
    expect( defaultFixedFee( 'EUR' ) ).toBe( 30 );
  } );

  it( 'returns 0 for zero-decimal currencies', () => {
    expect( defaultFixedFee( 'JPY' ) ).toBe( 0 );
    expect( defaultFixedFee( 'KRW' ) ).toBe( 0 );
  } );

  it( 'returns 300 for three-decimal currencies', () => {
    expect( defaultFixedFee( 'KWD' ) ).toBe( 300 );
    expect( defaultFixedFee( 'BHD' ) ).toBe( 300 );
  } );

  it( 'defaults to USD when no code provided', () => {
    expect( defaultFixedFee() ).toBe( 30 );
  } );
} );

// ── maxFixedFee ──

describe( 'maxFixedFee', () => {
  it( 'caps at 10 major units for two-decimal currencies', () => {
    expect( maxFixedFee( 'USD' ) ).toBe( 1000 );
  } );

  it( 'keeps a 1000 minor-unit floor for zero-decimal currencies', () => {
    expect( maxFixedFee( 'JPY' ) ).toBe( 1000 );
  } );

  it( 'caps at 10 major units for three-decimal currencies', () => {
    expect( maxFixedFee( 'KWD' ) ).toBe( 10000 );
  } );
} );

// ── calculateFee ──

describe( 'calculateFee', () => {
  it.each( [
    [ '$0 donation', 0, 31 ],
    [ '$25 donation', 2500, 106 ],
    [ '$50 donation', 5000, 180 ],
    [ '$100 donation', 10000, 330 ],
    [ '$10,000 donation', 1000000, 29897 ],
  ] )( 'covers the Stripe fee on a %s', ( name, amount, fee ) => {
    expect( calculateFee( amount, 0.029, 30 ) ).toBe( fee );
  } );

  it.each( [
    [ '$50', 5000, 345 ],
    [ '$100', 10000, 659 ],
  ] )(
    'covers Stripe and the 3%% platform fee so the nonprofit nets %s',
    ( name, amount, fee ) => {
      expect( calculateFee( amount, 0.029, 30, PLATFORM_FEE_RATE ) ).toBe(
        fee
      );

      const total = amount + fee;
      const stripeFee = Math.round( total * 0.029 + 30 );
      const platformFee = Math.round( total * 0.03 );
      expect( total - stripeFee - platformFee ).toBe( amount );
    }
  );

  it( 'works with a zero fixed fee (zero-decimal currency default)', () => {
    expect( calculateFee( 5000, 0.036, 0, 0, 'JPY' ) ).toBe( 187 );
  } );

  it( 'rounds to whole units for ISK and UGX', () => {
    expect( calculateFee( 50000, 0.029, 30, 0, 'ISK' ) ).toBe( 1500 );
    expect( calculateFee( 50000, 0.029, 30, PLATFORM_FEE_RATE, 'UGX' ) ).toBe(
      3200
    );
  } );
} );

// ── getTipTier ──

describe( 'getTipTier', () => {
  it( 'drops the default from 15% to 5% above 1,000 units', () => {
    expect( getTipTier( 100000, 'USD' ).defaultPercent ).toBe( 15 );
    expect( getTipTier( 100001, 'USD' ).defaultPercent ).toBe( 5 );
    expect( getTipTier( 100001, 'EUR' ).defaultPercent ).toBe( 5 );
  } );

  it( 'stays at 15% where 1,000 units is not comparable to $1,000', () => {
    expect( getTipTier( 500000, 'JPY' ).defaultPercent ).toBe( 15 );
    expect( getTipTier( 500000, 'MXN' ).defaultPercent ).toBe( 15 );
  } );
} );

// ── calculateTip ──

describe( 'calculateTip', () => {
  it.each( [
    [ '15% of $50', 5000, 15, 750 ],
    [ '20% of $50', 5000, 20, 1000 ],
    [ '0% of $50', 5000, 0, 0 ],
    [ '15% of $3.33, rounded up', 333, 15, 50 ],
    [ '10% of $10,000', 1000000, 10, 100000 ],
  ] )( 'calculates %s', ( name, amount, percent, tip ) => {
    expect( calculateTip( amount, percent ) ).toBe( tip );
  } );

  it( 'rounds to whole units for ISK and UGX', () => {
    expect( calculateTip( 555, 15, 'ISK' ) ).toBe( 100 );
    expect( calculateTip( 33333, 10, 'UGX' ) ).toBe( 3300 );
  } );
} );
