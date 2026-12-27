/* eslint-env jest */

import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import Settings from '../Settings';

jest.mock(
  '@wordpress/api-fetch',
  () => ( { __esModule: true, default: jest.fn() } ),
  { virtual: true }
);
jest.mock( '@wordpress/components', () => ( {
  Modal: ( { children } ) => <div role="dialog">{ children }</div>,
  Notice: () => null,
} ) );
jest.mock( '../settings/EmailsPanel', () => () => null );
jest.mock( '../settings/DonorPortalPanel', () => () => null );
jest.mock(
  '../settings/GeneralPanel',
  () =>
    ( {
      settings,
      updateField,
      handleMakeDefault,
      setDisconnectTarget,
      isDirty,
    } ) => (
      <div>
        <input
          aria-label="Name"
          value={ settings.org_name }
          onChange={ ( e ) => updateField( 'org_name', e.target.value ) }
        />
        <button onClick={ () => handleMakeDefault( 'acct_2' ) }>
          Make default
        </button>
        { settings.stripe_accounts?.map( ( account ) => (
          <button
            key={ account.account_id }
            onClick={ () => setDisconnectTarget( account ) }
          >
            { `Disconnect ${ account.account_id }` }
          </button>
        ) ) }
        <output>{ `${ settings.stripe_account_id } ${ isDirty }` }</output>
      </div>
    )
);

it( 'keeps unsaved edits when a Stripe account changes', async () => {
  const saved = { org_name: 'Old name', stripe_account_id: 'acct_1' };
  apiFetch.mockImplementation( ( { method } ) =>
    Promise.resolve(
      method === 'POST' ? { ...saved, stripe_account_id: 'acct_2' } : saved
    )
  );

  await act( async () => render( <Settings /> ) );
  fireEvent.change( screen.getByLabelText( 'Name' ), {
    target: { value: 'New name' },
  } );
  await act( async () =>
    fireEvent.click( screen.getByText( 'Make default' ) )
  );

  expect( screen.getByLabelText( 'Name' ).value ).toBe( 'New name' );
  expect( screen.getByText( 'acct_2 true' ) ).toBeTruthy();
} );

it( 'proves the Stripe connection was started here', async () => {
  window.history.replaceState(
    {},
    '',
    '/?page=settings&setup_code=a&site_id=b&connect_nonce=c'
  );
  apiFetch.mockResolvedValue( {} );

  await act( async () => render( <Settings /> ) );

  const [ { data } ] = apiFetch.mock.calls.find( ( [ { path } ] ) =>
    path.endsWith( '/stripe/connect' )
  );
  expect( data ).toMatchObject( {
    setup_code: 'a',
    site_id: 'b',
    connect_nonce: 'c',
  } );
  expect( window.location.search ).toBe( '?page=settings' );
} );

it.each( [
  [ '0', /isn’t ready to accept payments yet/ ],
  [ '1', /Stripe connected successfully!/ ],
] )(
  'reports on the new account, not the default one (charges_enabled=%s)',
  async ( chargesEnabled, message ) => {
    window.history.replaceState(
      {},
      '',
      `/?setup_code=a&site_id=b&charges_enabled=${ chargesEnabled }`
    );
    apiFetch.mockResolvedValue( {
      stripe_charges_enabled: chargesEnabled === '0',
    } );

    await act( async () => render( <Settings /> ) );

    expect( screen.getByText( message ) ).toBeTruthy();
  }
);

describe( 'Disconnect dialog', () => {
  const first = { account_id: 'acct_1', is_default: true };
  const second = { account_id: 'acct_2', is_default: false };

  it.each( [
    [ 'the only account', [ first ], 'acct_1', /will stop taking donations/ ],
    [
      'the default account',
      [ first, second ],
      'acct_1',
      /New donations will go through another connected account/,
    ],
    [
      'an additional account',
      [ first, second ],
      'acct_2',
      /will use your default account instead/,
    ],
  ] )(
    'says what happens for %s and to recurring donations',
    async ( _, accounts, target, message ) => {
      window.history.replaceState( {}, '', '/' );
      apiFetch.mockResolvedValue( { stripe_accounts: accounts } );
      await act( async () => render( <Settings /> ) );

      fireEvent.click( screen.getByText( `Disconnect ${ target }` ) );

      const dialog = screen.getByRole( 'dialog' ).textContent;
      expect( dialog ).toMatch( message );
      expect( dialog ).toMatch( /Recurring donations will continue/ );
      expect( dialog ).toMatch( /You can reconnect at any time/ );
    }
  );
} );
