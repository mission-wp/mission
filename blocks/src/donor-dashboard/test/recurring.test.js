/* eslint-env jest */

/**
 * Tests for the donor-dashboard recurring donation actions.
 */

const interactivity = require( '@wordpress/interactivity' );
const { recurringActions, recurringState } = require( '../actions/recurring' );

const ctx = interactivity._mockContext;

/**
 * Run a generator action to completion, awaiting yielded promises.
 *
 * @param {Object} generator Generator to drive.
 */
async function run( generator ) {
  let step = generator.next();
  while ( ! step.done ) {
    step = generator.next( await step.value );
  }
}

beforeEach( () => {
  jest.useFakeTimers();

  for ( const key of Object.keys( ctx ) ) {
    delete ctx[ key ];
  }
  const sub = { id: 12, currency: 'USD', started: 'Jan 5, 2026' };
  Object.assign( ctx, {
    restUrl: 'https://example.test/wp-json/',
    nonce: 'test-nonce',
    i18n: { confirmCancel: 'Vraiment annuler ?' },
    sub,
    recurring: { activeSubscriptions: [ sub ], cancelledSubscriptions: [] },
    toast: {},
  } );

  window.confirm = jest.fn( () => true );
  global.fetch = jest.fn( () => Promise.resolve( { ok: true } ) );
} );

afterEach( () => {
  jest.useRealTimers();
  delete global.fetch;
} );

describe( 'cancelSubscription', () => {
  it( 'asks in the site language, cancels, and moves the donation to Past', async () => {
    await run( recurringActions.cancelSubscription() );

    expect( window.confirm ).toHaveBeenCalledWith( 'Vraiment annuler ?' );
    expect( global.fetch ).toHaveBeenCalledWith(
      'https://example.test/wp-json/donor-dashboard/subscriptions/12/cancel',
      expect.objectContaining( { method: 'POST' } )
    );
    expect( ctx.recurring.activeSubscriptions ).toHaveLength( 0 );
    expect( ctx.recurring.cancelledSubscriptions[ 0 ].id ).toBe( 12 );
  } );

  it( 'does nothing when the donor backs out', async () => {
    window.confirm.mockReturnValue( false );
    await run( recurringActions.cancelSubscription() );

    expect( global.fetch ).not.toHaveBeenCalled();
    expect( ctx.recurring.activeSubscriptions ).toHaveLength( 1 );
  } );
} );

describe( 'typing a custom tip', () => {
  /**
   * Type into the tip field one key at a time, re-rendering the bound value
   * after every key the way the browser does.
   *
   * @param {string} text Keys to type.
   * @return {string} What the field shows afterwards.
   */
  function type( text ) {
    let shown = '';
    for ( const key of text ) {
      recurringActions.updateChangeCustomTipAmount( {
        target: { value: shown + key },
      } );
      shown = String( recurringState.changeCustomTipDisplayValue );
    }
    return shown;
  }

  it.each( [
    [ '5', 500 ],
    [ '10', 1000 ],
    [ '25', 2500 ],
    [ '7.50', 750 ],
  ] )( 'records %s as typed', ( text, minor ) => {
    expect( type( text ) ).toBe( text );
    expect( ctx.sub.changeCustomTipAmount ).toBe( minor );
  } );

  it( 'formats on blur and after using the stepper', () => {
    type( '25' );
    recurringActions.formatChangeCustomTip();
    expect( recurringState.changeCustomTipDisplayValue ).toBe( '25.00' );

    recurringActions.changeTipCustomUp();
    expect( recurringState.changeCustomTipDisplayValue ).toBe( '26.00' );
  } );
} );

describe( 'custom tip stepper', () => {
  it( 'moves by one whole unit in currencies without cents', () => {
    Object.assign( ctx.sub, { currency: 'JPY', changeCustomTipAmount: 500 } );
    recurringActions.changeTipCustomUp();
    expect( ctx.sub.changeCustomTipAmount ).toBe( 501 );
    recurringActions.changeTipCustomDown();
    expect( ctx.sub.changeCustomTipAmount ).toBe( 500 );
  } );
} );

describe( 'changing the amount with the fee covered', () => {
  beforeEach( () => {
    ctx.restUrl = 'https://example.test/wp-json/';
    ctx.nonce = 'n';
    Object.assign( ctx.sub, {
      status: 'active',
      amount: 5000,
      tipAmount: 0,
      feeAmount: 0,
      feeModeFlat: false,
      stripeFeePercent: 2.9,
      stripeFeeFixed: 30,
      changeAmountInput: '60',
      changeFeeRecoveryChecked: true,
      changeIsCustomTip: true,
      changeCustomTipAmount: 0,
    } );
    global.fetch = jest.fn( () =>
      Promise.resolve( { ok: true, json: () => Promise.resolve( {} ) } )
    );
  } );

  afterEach( () => {
    delete global.fetch;
  } );

  it( 'sends the fee-inclusive amount but shows the donation', async () => {
    await run( recurringActions.submitChangeAmount() );

    const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );
    expect( body.fee_amount ).toBe( 210 );
    expect( body.donation_amount ).toBe( 6210 );
    expect( ctx.sub.amount ).toBe( 6000 );
    expect( ctx.sub.formattedAmount ).toBe( '$60.00' );
  } );

  it( 'opens again with the donation, not the fee-inclusive amount', async () => {
    await run( recurringActions.submitChangeAmount() );
    ctx.recurring = { activeSubscriptions: [ ctx.sub ] };
    recurringActions.openChangeAmount();

    expect( ctx.sub.changeAmountInput ).toBe( '60' );
  } );
} );

describe( 'past-due subscriptions', () => {
  it( 'are neither active nor paused', () => {
    ctx.sub.status = 'past_due';

    expect( recurringState.subIsPastDue ).toBe( true );
    expect( recurringState.subIsActive ).toBe( false );
    expect( recurringState.subIsPaused ).toBe( false );
  } );
} );

describe( 'past-due message', () => {
  it.each( [
    [ 'past_due', false, true, false ],
    [ 'past_due', true, false, true ],
    [ 'active', true, false, false ],
  ] )(
    'for a %s donation (managed elsewhere: %s)',
    ( status, managedElsewhere, cardCheck, contact ) => {
      Object.assign( ctx.sub, { status, managedElsewhere } );

      expect( recurringState.subNeedsCardCheck ).toBe( cardCheck );
      expect( recurringState.subNeedsContact ).toBe( contact );
    }
  );
} );
