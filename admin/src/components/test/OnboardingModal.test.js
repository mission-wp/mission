/* eslint-env jest */

import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import OnboardingModal from '../OnboardingModal';

jest.mock(
  '@wordpress/api-fetch',
  () => ( { __esModule: true, default: jest.fn() } ),
  { virtual: true }
);
jest.mock( '../onboarding/StepBasics', () => ( { data, updateData } ) => (
  <>
    <input
      aria-label="Name"
      value={ data.org_name }
      onChange={ ( e ) => updateData( { org_name: e.target.value } ) }
    />
    <output>{ `${ data.org_country } ${ data.primary_color }` }</output>
  </>
) );
jest.mock( '../onboarding/StepCampaign', () => () => null );
jest.mock( '../onboarding/StepDetails', () => () => null );

const DRAFT_KEY = 'missiondp_onboarding_draft';
const STORED = {
  org_name: 'Site title',
  org_country: 'US',
  primary_color: '#2fa36b',
};
const DRAFT = {
  org_name: 'Helping Hands',
  org_country: 'CA',
  primary_color: '#112233',
};

let onComplete;
let posts;

const open = () =>
  act( async () => render( <OnboardingModal onComplete={ onComplete } /> ) );
const draft = () =>
  JSON.parse( window.localStorage.getItem( DRAFT_KEY ) )?.data;

beforeEach( () => {
  jest.useFakeTimers();
  window.localStorage.clear();
  window.missiondpAdmin = { restNonce: 'n' };
  window.history.replaceState( {}, '', '/' );
  onComplete = jest.fn();
  posts = [];
  apiFetch.mockImplementation( ( { method, path, data } ) => {
    if ( method === 'POST' ) {
      posts.push( { path, data } );
      return Promise.resolve( {} );
    }
    return Promise.resolve( STORED );
  } );
} );

afterEach( () => {
  jest.useRealTimers();
} );

describe( 'OnboardingModal', () => {
  it( 'keeps earlier answers when coming back from Stripe', async () => {
    window.localStorage.setItem(
      DRAFT_KEY,
      JSON.stringify( { data: DRAFT, step: 3 } )
    );
    await open();

    expect( screen.getByLabelText( 'Name' ).value ).toBe( 'Helping Hands' );
    expect( screen.getByText( 'CA #112233' ) ).toBeTruthy();
  } );

  it( 'fills in stored settings the admin has not answered', async () => {
    window.localStorage.setItem(
      DRAFT_KEY,
      JSON.stringify( { data: { org_country: 'CA' }, step: 1 } )
    );
    await open();

    expect( screen.getByLabelText( 'Name' ).value ).toBe( 'Site title' );
    expect( screen.getByText( 'CA #2fa36b' ) ).toBeTruthy();
  } );

  it( 'stays open and says so when saving fails', async () => {
    await open();
    fireEvent.change( screen.getByLabelText( 'Name' ), {
      target: { value: 'Helping Hands' },
    } );
    apiFetch.mockRejectedValue( new Error( 'You are offline.' ) );

    await act( async () => fireEvent.click( screen.getByTitle( 'Close' ) ) );
    act( () => jest.runAllTimers() );

    expect( screen.getByRole( 'alert' ).textContent ).toContain(
      'You are offline.'
    );
    expect( onComplete ).not.toHaveBeenCalled();
    expect( draft().org_name ).toBe( 'Helping Hands' );

    fireEvent.click( screen.getByText( 'Close without saving' ) );
    act( () => jest.runAllTimers() );

    expect( onComplete ).toHaveBeenCalledTimes( 1 );
    expect( draft().org_name ).toBe( 'Helping Hands' );
  } );

  it( 'creates the first campaign only once', async () => {
    window.localStorage.setItem(
      DRAFT_KEY,
      JSON.stringify( {
        data: { campaign_name: 'Drive', campaign_goal: '100' },
        step: 5,
      } )
    );
    await open();
    await act( async () => {
      fireEvent.keyDown( document, { key: 'Escape' } );
      fireEvent.keyDown( document, { key: 'Escape' } );
    } );

    expect(
      posts.filter( ( { path } ) => path.endsWith( '/campaigns' ) )
    ).toHaveLength( 1 );
  } );

  it( 'says when Stripe could not be connected', async () => {
    window.history.replaceState( {}, '', '/?setup_code=a&site_id=b' );
    apiFetch.mockImplementation( ( { method } ) =>
      method === 'POST'
        ? Promise.reject( new Error( 'The code has expired.' ) )
        : Promise.resolve( STORED )
    );
    await open();

    expect( screen.getByText( 'The code has expired.' ) ).toBeTruthy();
  } );

  it( 'proves the Stripe connection was started here', async () => {
    window.history.replaceState(
      {},
      '',
      '/?page=mission&setup_code=a&site_id=b&connect_nonce=c'
    );
    await open();

    expect(
      posts.find( ( { path } ) => path.endsWith( '/stripe/connect' ) ).data
    ).toMatchObject( { setup_code: 'a', site_id: 'b', connect_nonce: 'c' } );
    expect( window.location.search ).toBe( '?page=mission' );
  } );

  it( 'warns when the new Stripe account cannot take payments', async () => {
    window.history.replaceState(
      {},
      '',
      '/?setup_code=a&site_id=b&charges_enabled=0'
    );
    apiFetch.mockImplementation( ( { method } ) =>
      Promise.resolve(
        method === 'POST' ? { stripe_charges_enabled: true } : STORED
      )
    );
    await open();

    expect(
      screen.getByText( /isn’t ready to accept payments yet/ )
    ).toBeTruthy();
  } );
} );
