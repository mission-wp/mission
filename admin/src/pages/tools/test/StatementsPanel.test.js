/* eslint-env jest */

import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import StatementsPanel from '../StatementsPanel';

// @wordpress/api-fetch is a webpack external (not installed), so the mock
// must be virtual.
jest.mock(
  '@wordpress/api-fetch',
  () => ( {
    __esModule: true,
    default: jest.fn(),
  } ),
  { virtual: true }
);
jest.mock( '@wordpress/components', () => ( {
  Modal: ( { children } ) => <div role="dialog">{ children }</div>,
  Button: ( { children, onClick } ) => (
    <button onClick={ onClick }>{ children }</button>
  ),
  __experimentalHStack: ( { children } ) => <div>{ children }</div>,
  __experimentalVStack: ( { children } ) => <div>{ children }</div>,
  __experimentalText: ( { children } ) => <p>{ children }</p>,
} ) );

const overview = ( overrides = {} ) => ( {
  year: 2025,
  years: [ 2026, 2025, 2024 ],
  counts: { donors: 50, ready: 40, sent: 7, opted_out: 3 },
  minutes: 2,
  problems: [],
  run: null,
  blocked_reason: '',
  email_enabled: true,
  ...overrides,
} );

const run = ( overrides = {} ) => ( {
  year: 2025,
  status: 'running',
  total: 40,
  remaining: 20,
  sent: 20,
  percentage: 50,
  error: '',
  minutes_left: 1,
  ...overrides,
} );

/**
 * Answer requests from a map of "METHOD path" to a response or handler.
 *
 * @param {Object} routes Responses by route, without the API prefix.
 */
function mockRoutes( routes ) {
  apiFetch.mockImplementation( async ( { path, method = 'GET', data } ) => {
    const route = `${ method } ${ path.replace(
      '/mission-donation-platform/v1',
      ''
    ) }`;
    if ( ! ( route in routes ) ) {
      throw new Error( `Unmocked route: ${ route }` );
    }
    return 'function' === typeof routes[ route ]
      ? routes[ route ]( data )
      : routes[ route ];
  } );
}

describe( 'StatementsPanel', () => {
  beforeEach( () => {
    jest.useFakeTimers();
    window.missiondpAdmin = {
      restUrl: 'https://example.org/wp-json/mission-donation-platform/v1/',
      restNonce: 'nonce',
    };
  } );

  afterEach( () => {
    jest.useRealTimers();
    jest.clearAllMocks();
    delete window.missiondpAdmin;
  } );

  it( 'asks before emailing, then shows progress until the run ends', async () => {
    mockRoutes( {
      'GET /statements': overview(),
      'POST /statements/send': overview( { run: run() } ),
      'GET /statements?year=2025': overview( {
        counts: { donors: 50, ready: 0, sent: 47, opted_out: 3 },
      } ),
    } );
    render( <StatementsPanel /> );

    fireEvent.click( await screen.findByText( 'Email 40 donors' ) );
    expect( apiFetch ).toHaveBeenCalledTimes( 1 );

    fireEvent.click( screen.getByText( 'Send emails' ) );
    expect(
      await screen.findByText( '20 emailed, 20 waiting', { exact: false } )
    ).toBeTruthy();
    expect( screen.queryByText( 'Send emails' ) ).toBeNull();

    await act( () => jest.advanceTimersByTimeAsync( 5000 ) );
    expect( screen.queryByRole( 'progressbar' ) ).toBeNull();
    expect(
      screen.getByText( 'Finished emailing 2025 statements.' )
    ).toBeTruthy();
    expect( screen.getByText( 'Email donors' ).disabled ).toBe( true );
  } );

  it( 'shows why a run paused and lets it resume', async () => {
    mockRoutes( {
      'GET /statements': overview( {
        run: run( { status: 'paused', error: 'SMTP connect() failed.' } ),
      } ),
      'POST /statements/resume': overview( { run: run() } ),
    } );
    render( <StatementsPanel /> );

    expect( await screen.findByRole( 'alert' ) ).toHaveProperty(
      'textContent',
      'SMTP connect() failed.'
    );
    fireEvent.click( screen.getByText( 'Resume' ) );
    expect(
      await screen.findByText( 'Emailing 2025 statements' )
    ).toBeTruthy();
  } );

  it( 'blocks sending for a year that is not over', async () => {
    mockRoutes( {
      'GET /statements': overview(),
      'GET /statements?year=2026': overview( {
        year: 2026,
        blocked_reason: 'Not over yet.',
      } ),
    } );
    render( <StatementsPanel /> );

    await screen.findByText( 'Email 40 donors' );
    fireEvent.change( screen.getByLabelText( 'Year' ), {
      target: { value: '2026' },
    } );

    expect( await screen.findByText( 'Not over yet.' ) ).toBeTruthy();
    expect( screen.getByText( 'Email 40 donors' ).disabled ).toBe( true );
  } );

  it( 'ignores a slow answer for a year that is no longer selected', async () => {
    let answer2024;
    mockRoutes( {
      'GET /statements': overview(),
      'GET /statements?year=2024': () =>
        new Promise( ( resolve ) => ( answer2024 = resolve ) ),
      'GET /statements?year=2026': overview( {
        year: 2026,
        counts: { donors: 9, ready: 9, sent: 0, opted_out: 0 },
      } ),
    } );
    render( <StatementsPanel /> );
    await screen.findByText( 'Email 40 donors' );

    const select = screen.getByLabelText( 'Year' );
    fireEvent.change( select, { target: { value: '2024' } } );
    fireEvent.change( select, { target: { value: '2026' } } );
    await screen.findByText( 'Email 9 donors' );
    await act( async () => answer2024( overview( { year: 2024 } ) ) );

    expect( select.value ).toBe( '2026' );
    expect( screen.getByText( 'Email 9 donors' ) ).toBeTruthy();
  } );

  it( 'builds the ZIP step by step, then downloads it', async () => {
    const steps = [];
    const click = jest
      .spyOn( window.HTMLAnchorElement.prototype, 'click' )
      .mockImplementation( function () {
        steps.push( this.href );
      } );
    mockRoutes( {
      'GET /statements': overview(),
      'POST /statements/zip': ( data ) => {
        steps.push( data );
        return {
          token: 'abc',
          done: data.token ? 50 : 30,
          total: 50,
          finished: !! data.token,
        };
      },
    } );
    render( <StatementsPanel /> );

    fireEvent.click( await screen.findByText( 'Download ZIP' ) );
    await screen.findByText( 'Download ZIP' );

    expect( steps ).toEqual( [
      { year: 2025 },
      { token: 'abc' },
      'https://example.org/wp-json/mission-donation-platform/v1/statements/zip?token=abc&_wpnonce=nonce',
    ] );
    click.mockRestore();
  } );
} );
