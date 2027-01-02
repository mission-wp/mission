/* eslint-env jest */

import { render, screen } from '@testing-library/react';
import MovedSubscriptions from '../migration/MovedSubscriptions';

jest.mock( '@wordpress/components', () => ( {
  ExternalLink: ( { children } ) => <a href="#test">{ children }</a>,
} ) );

const show = ( moved ) =>
  render(
    <MovedSubscriptions
      moved={ {
        not_found: [],
        to_cancel: [],
        unseen: [],
        running: 3,
        checking: 0,
        payments_added: 0,
        ...moved,
      } }
    />
  );

beforeEach( () => {
  window.missiondpAdmin = {
    restUrl: 'https://example.com/wp-json/mission/',
    stripeConnected: true,
  };
} );

describe( 'MovedSubscriptions', () => {
  it( 'names the Stripe account to connect', () => {
    show( {
      running: 0,
      not_found: [
        {
          id: 1,
          donor_name: 'Ada',
          amount: 2500,
          currency: 'usd',
          frequency: 'monthly',
          stripe_account: 'Food bank',
          gateway_subscription_id: 'sub_1',
        },
      ],
    } );

    expect(
      screen.getByText( 'Not found in your Stripe account' )
    ).toBeTruthy();
    expect( screen.getByText( 'Food bank' ) ).toBeTruthy();
    expect( screen.getByText( 'Download list' ) ).toBeTruthy();
  } );

  it( 'reports the background check until it is done', () => {
    const { unmount } = show( { checking: 2, payments_added: 5 } );
    expect( screen.getByRole( 'status' ).textContent ).toContain(
      '2 donations'
    );
    unmount();

    show( { payments_added: 5 } );
    expect( screen.getByRole( 'status' ).textContent ).toContain(
      'added 5 payments'
    );
  } );
} );
