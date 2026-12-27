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
  Modal: () => null,
  Notice: () => null,
} ) );
jest.mock( '../settings/EmailsPanel', () => () => null );
jest.mock( '../settings/DonorPortalPanel', () => () => null );
jest.mock(
  '../settings/GeneralPanel',
  () =>
    ( { settings, updateField, handleMakeDefault, isDirty } ) => (
      <div>
        <input
          aria-label="Name"
          value={ settings.org_name }
          onChange={ ( e ) => updateField( 'org_name', e.target.value ) }
        />
        <button onClick={ () => handleMakeDefault( 'acct_2' ) }>
          Make default
        </button>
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
