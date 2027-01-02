/* eslint-env jest */
import { render } from '@testing-library/react';

import ManagedElsewhereNotice from '../ManagedElsewhereNotice';

jest.mock( '@wordpress/components', () => ( {
  ExternalLink: ( { href, children } ) => <a href={ href }>{ children }</a>,
  Notice: ( { children } ) => <div>{ children }</div>,
} ) );

const STRIPE = {
  stripe_url: 'https://dashboard.stripe.com/subscriptions/sub_1',
  payments_left: null,
  last_payment_date: null,
  date_next_renewal: '2027-01-05 16:00:00',
};
const text = ( subscription ) =>
  render( <ManagedElsewhereNotice subscription={ subscription } /> ).container
    .textContent;

describe( 'ManagedElsewhereNotice', () => {
  const nextDay = new Date( '2027-01-05T16:00:00Z' ).toLocaleDateString();

  it( 'names the day of the next charge once every payment is made', () => {
    expect( text( { ...STRIPE, payments_left: 0 } ) ).toContain(
      `charged again on ${ nextDay }.`
    );
  } );

  it( 'names the day of the last payment while some are left', () => {
    expect(
      text( {
        ...STRIPE,
        payments_left: 1,
        last_payment_date: '2027-01-05 16:00:00',
      } )
    ).toContain( `last payment on ${ nextDay }.` );
  } );

  it( 'only offers Stripe when the donation is on Stripe', () => {
    expect( text( STRIPE ) ).toContain( 'Open in Stripe' );
    expect( text( { ...STRIPE, stripe_url: null } ) ).not.toContain(
      'Open in Stripe'
    );
  } );
} );
