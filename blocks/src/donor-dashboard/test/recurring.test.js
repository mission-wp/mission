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
