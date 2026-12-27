/* eslint-env jest */

/**
 * Tests for the donation form pure utility functions.
 */
import {
  getEffectiveAmount,
  getAmountsForFrequency,
  resetAmountForFrequency,
  getFeeParams,
  getPaymentStep,
  validateCustomFields,
  resolveSubmitTip,
  zeroTip,
  TIP_GUARD_OPTS,
} from '../utils';

jest.mock( '@shared/tip-guard', () => ( {
  isTipSuppressed: jest.fn( () => false ),
} ) );

const { isTipSuppressed } = require( '@shared/tip-guard' );

// ── zeroTip ──

describe( 'zeroTip', () => {
  it( 'clears the percentage and custom tip state', () => {
    const ctx = {
      selectedTipPercent: 15,
      isCustomTip: true,
      customTipAmount: 300,
    };
    zeroTip( ctx );
    expect( ctx ).toEqual( {
      selectedTipPercent: 0,
      isCustomTip: false,
      customTipAmount: 0,
    } );
  } );
} );

// ── resolveSubmitTip ──

describe( 'resolveSubmitTip', () => {
  const ctx = {
    selectedTipPercent: 15,
    isCustomTip: false,
    customTipAmount: 0,
    settings: { tipEnabled: true, currency: 'USD' },
  };

  beforeEach( () => {
    isTipSuppressed.mockClear();
    isTipSuppressed.mockReturnValue( false );
    document.body.innerHTML =
      '<section class="root"><div class="mission-df-tip"></div></section>';
  } );

  it( 'sends the tip in tip mode when the section is shown', () => {
    const root = document.querySelector( '.root' );
    expect( resolveSubmitTip( ctx, root, 10000 ) ).toEqual( {
      tipHidden: false,
      tipAmount: 1500,
      feeMode: 'tip',
    } );
    expect( isTipSuppressed ).toHaveBeenCalledWith(
      document.querySelector( '.mission-df-tip' ),
      root,
      TIP_GUARD_OPTS
    );
  } );

  it( 'falls back to the flat fee with no tip when suppressed', () => {
    isTipSuppressed.mockReturnValue( true );
    expect(
      resolveSubmitTip( ctx, document.querySelector( '.root' ), 10000 )
    ).toEqual( { tipHidden: true, tipAmount: 0, feeMode: 'flat' } );
  } );

  it( 'never consults the guard when tips are disabled', () => {
    const flatCtx = { ...ctx, settings: { tipEnabled: false } };
    expect(
      resolveSubmitTip( flatCtx, document.querySelector( '.root' ), 10000 )
    ).toEqual( { tipHidden: false, tipAmount: 0, feeMode: 'flat' } );
    expect( isTipSuppressed ).not.toHaveBeenCalled();
  } );

  it( 'passes a null container to the guard when the section is gone', () => {
    document.querySelector( '.mission-df-tip' ).remove();
    resolveSubmitTip( ctx, document.querySelector( '.root' ), 10000 );
    expect( isTipSuppressed ).toHaveBeenCalledWith(
      null,
      document.querySelector( '.root' ),
      TIP_GUARD_OPTS
    );
  } );
} );

// ── getEffectiveAmount ──

describe( 'getEffectiveAmount', () => {
  it.each( [
    [ 'the selected preset', false, '', 5000, 'USD', 5000 ],
    [ '0 when nothing is selected', false, '', 0, 'USD', 0 ],
    [ 'the custom amount in minor units', true, '25.00', 0, 'USD', 2500 ],
    [ 'a JPY custom amount unscaled', true, '500', 0, 'JPY', 500 ],
    [ '0 for an empty custom amount', true, '', 0, 'USD', 0 ],
    [ '0 for a non-numeric custom amount', true, 'abc', 0, 'USD', 0 ],
    [ 'USD minor units without a currency', true, '10.00', 0, undefined, 1000 ],
  ] )(
    'returns %s',
    (
      name,
      isCustomAmount,
      customAmountValue,
      selectedAmount,
      currency,
      expected
    ) => {
      expect(
        getEffectiveAmount( {
          isCustomAmount,
          customAmountValue,
          selectedAmount,
          settings: { currency },
        } )
      ).toBe( expected );
    }
  );
} );

// ── getAmountsForFrequency ──

describe( 'getAmountsForFrequency', () => {
  const ctx = {
    amountsByFrequency: {
      one_time: [ 1000, 2500, 5000 ],
      monthly: [ 500, 1000, 2500 ],
    },
  };

  it( 'returns correct array for the given frequency', () => {
    expect( getAmountsForFrequency( ctx, 'monthly' ) ).toEqual( [
      500, 1000, 2500,
    ] );
  } );

  it( 'falls back to one_time for unknown frequency', () => {
    expect( getAmountsForFrequency( ctx, 'biweekly' ) ).toEqual( [
      1000, 2500, 5000,
    ] );
  } );

  it( 'returns empty array when no amounts configured', () => {
    expect( getAmountsForFrequency( {}, 'monthly' ) ).toEqual( [] );
  } );
} );

// ── resetAmountForFrequency ──

describe( 'resetAmountForFrequency', () => {
  it( 'uses the per-frequency default and clears the custom amount', () => {
    const ctx = {
      amountsByFrequency: { monthly: [ 500, 1000, 2500 ] },
      defaultAmounts: { monthly: 1000 },
      selectedAmount: 5000,
      isCustomAmount: true,
      customAmountValue: '50',
    };
    resetAmountForFrequency( ctx, 'monthly' );
    expect( ctx.selectedAmount ).toBe( 1000 );
    expect( ctx.isCustomAmount ).toBe( false );
    expect( ctx.customAmountValue ).toBe( '' );
  } );

  it( 'falls back to first amount when no default', () => {
    const ctx = {
      amountsByFrequency: { quarterly: [ 1500, 3000, 7500 ] },
      defaultAmounts: {},
      selectedAmount: 5000,
      isCustomAmount: false,
      customAmountValue: '',
    };
    resetAmountForFrequency( ctx, 'quarterly' );
    expect( ctx.selectedAmount ).toBe( 1500 );
  } );

  it( 'sets 0 when no amounts and no default', () => {
    const ctx = {
      amountsByFrequency: {},
      defaultAmounts: {},
      selectedAmount: 5000,
      isCustomAmount: false,
      customAmountValue: '',
    };
    resetAmountForFrequency( ctx, 'weekly' );
    expect( ctx.selectedAmount ).toBe( 0 );
  } );
} );

// ── getFeeParams ──

describe( 'getFeeParams', () => {
  it( 'returns rate as decimal and fixed in minor units', () => {
    const ctx = { stripeFeePercent: 2.9, stripeFeeFixed: 30 };
    const { rate, fixed } = getFeeParams( ctx );
    expect( rate ).toBeCloseTo( 0.029 );
    expect( fixed ).toBe( 30 );
  } );

  it( 'uses defaults when context values are missing', () => {
    const { rate, fixed } = getFeeParams( {} );
    expect( rate ).toBeCloseTo( 0.029 );
    expect( fixed ).toBe( 30 );
  } );

  it( 'scales the default fixed fee with the currency', () => {
    expect( getFeeParams( { settings: { currency: 'JPY' } } ).fixed ).toBe( 0 );
    expect( getFeeParams( { settings: { currency: 'KWD' } } ).fixed ).toBe(
      300
    );
  } );

  it( 'respects custom fee values', () => {
    const ctx = { stripeFeePercent: 3.5, stripeFeeFixed: 50 };
    const { rate, fixed } = getFeeParams( ctx );
    expect( rate ).toBeCloseTo( 0.035 );
    expect( fixed ).toBe( 50 );
  } );
} );

// ── getPaymentStep ──

describe( 'getPaymentStep', () => {
  it( 'returns 3 when hasCustomFields is true', () => {
    expect( getPaymentStep( { hasCustomFields: true } ) ).toBe( 3 );
  } );

  it( 'returns 2 when hasCustomFields is false', () => {
    expect( getPaymentStep( { hasCustomFields: false } ) ).toBe( 2 );
  } );
} );

// ── validateCustomFields ──

describe( 'validateCustomFields', () => {
  it.each( [
    [ 'missing text', 'text', undefined, false ],
    [ 'whitespace-only text', 'text', '   ', false ],
    [ 'whitespace-only textarea', 'textarea', '  ', false ],
    [ 'unchecked checkbox', 'checkbox', false, false ],
    [ 'checked checkbox', 'checkbox', true, true ],
    [ 'empty multiselect', 'multiselect', [], false ],
    [ 'populated multiselect', 'multiselect', [ 'a', 'b' ], true ],
    [ 'empty select', 'select', '', false ],
    [ 'populated select', 'select', 'blue', true ],
  ] )( 'required field: %s', ( name, type, value, valid ) => {
    const ctx = {
      customFields: [ { id: 'field', type, required: true } ],
      customFieldValues: { field: value },
    };
    expect( validateCustomFields( ctx ) ).toBe( valid );
    expect( ctx.customFieldErrors ).toEqual( valid ? {} : { field: true } );
  } );

  it( 'skips non-required fields', () => {
    const ctx = {
      customFields: [
        { id: 'opt', type: 'text', required: false },
        { id: 'req', type: 'text', required: true },
      ],
      customFieldValues: { req: 'filled' },
    };
    expect( validateCustomFields( ctx ) ).toBe( true );
    expect( ctx.customFieldErrors ).toEqual( {} );
  } );

  it( 'validates multiple fields and reports all errors', () => {
    const ctx = {
      customFields: [
        { id: 'a', type: 'text', required: true },
        { id: 'b', type: 'checkbox', required: true },
        { id: 'c', type: 'multiselect', required: true },
      ],
      customFieldValues: {},
    };
    expect( validateCustomFields( ctx ) ).toBe( false );
    expect( ctx.customFieldErrors ).toEqual( { a: true, b: true, c: true } );
  } );
} );
