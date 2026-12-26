/* eslint-env jest */

import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import CampaignDetail from '../CampaignDetail';

const mockSavePage = jest.fn();

jest.mock(
  '@wordpress/api-fetch',
  () => ( { __esModule: true, default: jest.fn() } ),
  { virtual: true }
);
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ), {
  virtual: true,
} );
jest.mock( '@wordpress/data', () => ( {
  useDispatch: () => ( {
    saveEditedEntityRecord: mockSavePage,
    invalidateResolution: () => {},
  } ),
  useSelect: () => true,
} ) );
jest.mock( '@wordpress/components', () => ( {
  Spinner: () => null,
  __experimentalVStack: ( { children } ) => <div>{ children }</div>,
  __experimentalText: ( { children } ) => <p>{ children }</p>,
} ) );
jest.mock( '../CampaignHero', () => () => null );
jest.mock( '../CampaignTabNav', () => () => null );
jest.mock( '../tabs/OverviewTab', () => () => null );
jest.mock( '../tabs/SettingsTab', () => () => null );
jest.mock( '../tabs/EditPageTab', () => ( { onSave } ) => (
  <button onClick={ onSave }>Save</button>
) );

it( 'reports a campaign page that could not be saved', async () => {
  window.localStorage.setItem( 'mission_campaign_tab_1', 'edit-page' );
  apiFetch.mockResolvedValue( { id: 1, post_id: 5, title: 'Drive' } );

  // Like core: a failed save only rejects when throwOnError is set.
  mockSavePage.mockImplementation( ( kind, name, id, options ) =>
    options?.throwOnError
      ? Promise.reject( new Error( 'Updating failed.' ) )
      : Promise.resolve()
  );

  await act( async () => render( <CampaignDetail id={ 1 } /> ) );
  await act( async () => fireEvent.click( screen.getByText( 'Save' ) ) );

  expect( screen.queryByText( 'Campaign saved.' ) ).toBeNull();
  expect( screen.getByText( 'Updating failed.' ) ).toBeTruthy();
} );
