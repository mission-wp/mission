/* eslint-env jest */

import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import ImportPanel from '../ImportPanel';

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

const VALIDATION_FIXTURE = {
  file_id: 'file_1',
  filename: 'donors.csv',
  filesize: 2048,
  rows_detected: 10,
  rows_importable: 10,
  rows_skipped: 0,
  columns_matched: 2,
  duplicates: 0,
  warnings: [],
  preview_headers: [ 'email', 'first_name' ],
  preview_rows: [ [ 'a@example.com', 'A' ] ],
};

const jobFixture = ( overrides = {} ) => ( {
  job_id: 'job_1',
  status: 'processing',
  total_rows: 10,
  processed_rows: 5,
  percentage: 50,
  imported: 5,
  skipped: 0,
  updated: 0,
  errors: 0,
  ...overrides,
} );

/**
 * Point apiFetch at a route map: first key found in options.path wins.
 * Handlers receive the request options; non-function values resolve as-is.
 *
 * @param {Object} routes Map of path fragment to response or handler.
 */
function mockRoutes( routes ) {
  const merged = {
    'import/columns': {
      columns: [ 'email', 'first_name' ],
      required: [ 'email' ],
    },
    'import/active': {},
    ...routes,
  };
  apiFetch.mockImplementation( ( options ) => {
    const path = options.path || '';
    for ( const [ fragment, handler ] of Object.entries( merged ) ) {
      if ( path.includes( fragment ) ) {
        const result =
          typeof handler === 'function' ? handler( options ) : handler;
        return result instanceof Promise ? result : Promise.resolve( result );
      }
    }
    return Promise.reject( { message: `Unmocked path: ${ path }` } );
  } );
}

/**
 * Count apiFetch calls whose path contains the fragment.
 *
 * @param {string} fragment Path fragment.
 * @return {number} Matching call count.
 */
function callsTo( fragment ) {
  return apiFetch.mock.calls.filter( ( [ options ] ) =>
    ( options.path || '' ).includes( fragment )
  ).length;
}

/**
 * Fire a file selection through the hidden input.
 *
 * @param {HTMLElement} container Render container.
 * @param {File}        file      File to select.
 */
async function selectFile( container, file ) {
  const input = container.querySelector( 'input[type="file"]' );
  await act( async () => {
    fireEvent.change( input, { target: { files: [ file ] } } );
  } );
}

/**
 * Render the panel, choose a data type and flush the columns/active fetches.
 *
 * @param {string} type Data type to choose.
 * @return {Object} Testing-library render utils.
 */
async function renderPanel( type = 'donors' ) {
  let utils;
  await act( async () => {
    utils = render( <ImportPanel /> );
  } );
  if ( 'all' !== type ) {
    await act( async () => {
      fireEvent.change( screen.getByLabelText( 'Data type' ), {
        target: { value: type },
      } );
    } );
  }
  return utils;
}

/**
 * Drive the panel from upload through validation into a started import.
 *
 * @param {HTMLElement} container Render container.
 */
async function startImport( container ) {
  await selectFile(
    container,
    new File( [ 'email\na@example.com' ], 'donors.csv', { type: 'text/csv' } )
  );
  await act( async () => {
    fireEvent.click(
      screen.getByRole( 'button', { name: /Import 10 Donors/i } )
    );
  } );
}

describe( 'ImportPanel', () => {
  beforeEach( () => {
    jest.useFakeTimers();
    window.missiondpAdmin = {
      currency: 'USD',
      restUrl: 'http://example.com/wp-json/mission-donation-platform/v1/',
      restNonce: 'nonce',
      adminUrl: 'http://example.com/wp-admin/',
    };
    apiFetch.mockReset();
    mockRoutes( {} );
  } );

  afterEach( () => {
    jest.useRealTimers();
    delete window.missiondpAdmin;
  } );

  // -----------------------------------------------------------------------
  // Upload state.
  // -----------------------------------------------------------------------

  it( 'asks for the export ZIP until a data type is chosen', async () => {
    const { container } = await renderPanel( 'all' );
    const input = container.querySelector( 'input[type="file"]' );

    expect(
      screen.getByText( 'Drag and drop your export ZIP file here' )
    ).toBeTruthy();
    expect( input.accept ).toBe( '.zip' );
    expect( screen.queryByText( 'Supported columns:' ) ).toBeNull();
    expect( callsTo( 'import/columns' ) ).toBe( 0 );

    await selectFile( container, new File( [ 'x' ], 'donors.csv' ) );
    expect( screen.getByRole( 'alert' ).textContent ).toContain(
      'choose its data type first'
    );
    expect( callsTo( 'import/validate' ) ).toBe( 0 );
  } );

  it( 'renders the upload state with expected columns', async () => {
    const { container } = await renderPanel();

    expect( screen.getByText( 'Import Data' ) ).toBeTruthy();
    expect(
      screen.getByText( 'Drag and drop your CSV or JSON file here' )
    ).toBeTruthy();
    expect( container.querySelector( 'input[type="file"]' ).accept ).toBe(
      '.csv,.json'
    );
    expect( screen.getByText( 'first_name' ) ).toBeTruthy();
    expect( callsTo( 'import/columns?type=donors' ) ).toBe( 1 );
  } );

  it( 'rejects unsupported file extensions without an API call', async () => {
    const { container } = await renderPanel();

    await selectFile(
      container,
      new File( [ 'x' ], 'export.zip', { type: 'application/zip' } )
    );

    expect( screen.getByRole( 'alert' ).textContent ).toContain(
      'To import a ZIP, choose "All" as the data type.'
    );
    expect( callsTo( 'import/validate' ) ).toBe( 0 );
  } );

  it( 'rejects files over the 10 MB limit without an API call', async () => {
    const { container } = await renderPanel();

    const big = new File( [ 'x' ], 'big.csv', { type: 'text/csv' } );
    Object.defineProperty( big, 'size', { value: 10 * 1024 * 1024 + 1 } );
    await selectFile( container, big );

    expect( screen.getByRole( 'alert' ).textContent ).toContain(
      'File exceeds the 10 MB limit.'
    );
    expect( callsTo( 'import/validate' ) ).toBe( 0 );
  } );

  // -----------------------------------------------------------------------
  // Validation state.
  // -----------------------------------------------------------------------

  it( 'shows the validation summary after a successful upload', async () => {
    mockRoutes( { 'import/validate': VALIDATION_FIXTURE } );
    const { container } = await renderPanel();

    await selectFile(
      container,
      new File( [ 'email\na@example.com' ], 'donors.csv', { type: 'text/csv' } )
    );

    expect( screen.getByText( 'File Summary' ) ).toBeTruthy();
    expect( screen.getByText( 'donors.csv' ) ).toBeTruthy();
    expect( screen.getByText( '2.0 KB' ) ).toBeTruthy();
    expect( screen.getByText( 'rows detected' ) ).toBeTruthy();
    expect(
      screen.getByRole( 'button', { name: /Import 10 Donors/i } )
    ).toBeTruthy();
  } );

  it( 'stays in the upload state when validation fails', async () => {
    mockRoutes( {
      'import/validate': () =>
        Promise.reject( { message: 'The file is empty.' } ),
    } );
    const { container } = await renderPanel();

    await selectFile(
      container,
      new File( [ '' ], 'donors.csv', { type: 'text/csv' } )
    );

    expect( screen.getByRole( 'alert' ).textContent ).toContain(
      'The file is empty.'
    );
    expect( screen.getByText( 'Import Data' ) ).toBeTruthy();
  } );

  it( 'sends the selected duplicate strategy when starting the import', async () => {
    mockRoutes( {
      'import/validate': { ...VALIDATION_FIXTURE, duplicates: 4 },
      'import/start': jobFixture(),
      'import/status': jobFixture(),
    } );
    const { container } = await renderPanel();

    await selectFile(
      container,
      new File( [ 'email\na@example.com' ], 'donors.csv', { type: 'text/csv' } )
    );

    expect( screen.getByText( 'Import Options' ) ).toBeTruthy();
    await act( async () => {
      fireEvent.click( screen.getByText( 'Update existing' ) );
    } );

    await act( async () => {
      fireEvent.click(
        screen.getByRole( 'button', { name: /Import 10 Donors/i } )
      );
    } );

    const startCall = apiFetch.mock.calls.find( ( [ options ] ) =>
      ( options.path || '' ).includes( 'import/start' )
    );
    expect( startCall[ 0 ].data ).toEqual( {
      file_id: 'file_1',
      duplicate_strategy: 'update',
    } );
  } );

  // -----------------------------------------------------------------------
  // Progress state and polling.
  // -----------------------------------------------------------------------

  it( 'enters the progress state and polls every two seconds', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture(),
      'import/status': jobFixture(),
    } );
    const { container } = await renderPanel();

    await startImport( container );

    expect( screen.getByText( 'Importing your donors' ) ).toBeTruthy();
    const initial = callsTo( 'import/status' );

    await act( async () => {
      jest.advanceTimersByTime( 2000 );
    } );
    expect( callsTo( 'import/status' ) ).toBe( initial + 1 );

    await act( async () => {
      jest.advanceTimersByTime( 4000 );
    } );
    expect( callsTo( 'import/status' ) ).toBe( initial + 3 );
  } );

  it( 'ignores a slow status answer that is older than the one shown', async () => {
    let answerFirstPoll;
    let polls = 0;
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture( { status: 'queued', processed_rows: 0 } ),
      'import/status': () => {
        polls++;
        return 1 === polls
          ? new Promise( ( resolve ) => ( answerFirstPoll = resolve ) )
          : jobFixture( {
              status: 'completed',
              processed_rows: 10,
              imported: 10,
              percentage: 100,
            } );
      },
    } );
    const { container } = await renderPanel();
    await startImport( container );

    await act( async () => {
      jest.advanceTimersByTime( 2000 );
    } );
    expect( polls ).toBe( 2 );

    await act( async () => {
      answerFirstPoll( jobFixture( { status: 'queued', imported: 0 } ) );
    } );
    await act( async () => {
      jest.advanceTimersByTime( 6000 );
    } );

    expect( screen.getByText( 'Import complete' ) ).toBeTruthy();
    expect( polls ).toBe( 2 );
  } );

  it( 'reaches the success state and stops polling when the job completes', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture(),
      'import/status': jobFixture( {
        status: 'completed',
        processed_rows: 10,
        percentage: 100,
        imported: 8,
        skipped: 2,
      } ),
    } );
    const { container } = await renderPanel();

    await startImport( container );

    // First poll returns the terminal status; the success screen waits out
    // the minimum progress duration (2500ms for 10 rows).
    await act( async () => {
      jest.advanceTimersByTime( 3000 );
    } );

    expect( screen.getByText( 'Import complete' ) ).toBeTruthy();
    expect(
      screen.getByText(
        '8 donors were successfully imported. 2 duplicates were skipped.'
      )
    ).toBeTruthy();

    const settled = callsTo( 'import/status' );
    await act( async () => {
      jest.advanceTimersByTime( 10000 );
    } );
    expect( callsTo( 'import/status' ) ).toBe( settled );
  } );

  it( 'mentions images that were left out when no row failed', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture( {
        status: 'completed',
        percentage: 100,
        error_details: [ { row: 3, message: 'Left out: photo.jpg' } ],
      } ),
    } );
    const { container } = await renderPanel();
    await startImport( container );
    await act( async () => {
      jest.advanceTimersByTime( 6000 );
    } );

    expect( screen.getByText( /images could not be copied/ ) ).toBeTruthy();
    expect( screen.getByText( 'Left out: photo.jpg' ) ).toBeTruthy();
    expect( screen.queryByText( 'Show error details' ) ).toBeNull();
  } );

  it( 'reaches the failed state with the backend error message', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture(),
      'import/status': jobFixture( {
        status: 'failed',
        last_error: 'Row 7 exploded.',
        imported: 3,
      } ),
    } );
    const { container } = await renderPanel();

    await startImport( container );
    await act( async () => {
      jest.advanceTimersByTime( 3000 );
    } );

    expect( screen.getByText( 'Import failed' ) ).toBeTruthy();
    expect( screen.getByText( 'Row 7 exploded.' ) ).toBeTruthy();
    expect(
      screen.getByText( '3 imported, 0 updated, 0 skipped before the failure.' )
    ).toBeTruthy();
  } );

  it( 'shows the start error and returns to validation when the import cannot start', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': () => Promise.reject( { message: 'Server said no.' } ),
    } );
    const { container } = await renderPanel();

    await startImport( container );

    expect( screen.getByRole( 'alert' ).textContent ).toContain(
      'Server said no.'
    );
    expect( screen.getByText( 'File Summary' ) ).toBeTruthy();
  } );

  it( 'resumes the existing job when start returns a 409 conflict', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': () =>
        Promise.reject( {
          code: 'import_in_progress',
          data: { job: jobFixture( { job_id: 'job_existing' } ) },
        } ),
      'import/status': jobFixture( { job_id: 'job_existing' } ),
    } );
    const { container } = await renderPanel();

    await startImport( container );

    expect( screen.getByText( 'Importing your donors' ) ).toBeTruthy();

    await act( async () => {
      jest.advanceTimersByTime( 2000 );
    } );
    const statusCall = apiFetch.mock.calls.find( ( [ options ] ) =>
      ( options.path || '' ).includes( 'import/status' )
    );
    expect( statusCall[ 0 ].path ).toContain( 'job_id=job_existing' );
  } );

  it( 'resumes an in-flight job found on mount', async () => {
    mockRoutes( {
      'import/active': {
        job: jobFixture( { job_id: 'job_resumed', type: 'campaigns' } ),
      },
      'import/status': jobFixture( {
        job_id: 'job_resumed',
        type: 'campaigns',
      } ),
    } );
    await renderPanel( 'all' );

    expect( screen.getByText( 'Importing your campaigns' ) ).toBeTruthy();
    await act( async () => {
      jest.advanceTimersByTime( 2000 );
    } );
    expect( callsTo( 'job_id=job_resumed' ) ).toBeGreaterThan( 0 );
  } );

  it( 'stops polling on unmount', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture(),
      'import/status': jobFixture(),
    } );
    const { container, unmount } = await renderPanel();

    await startImport( container );
    await act( async () => {
      jest.advanceTimersByTime( 2000 );
    } );
    const beforeUnmount = callsTo( 'import/status' );

    unmount();
    await act( async () => {
      jest.advanceTimersByTime( 10000 );
    } );

    expect( callsTo( 'import/status' ) ).toBe( beforeUnmount );
  } );

  it( 'returns to the upload state from the success screen', async () => {
    mockRoutes( {
      'import/validate': VALIDATION_FIXTURE,
      'import/start': jobFixture(),
      'import/status': jobFixture( {
        status: 'completed',
        processed_rows: 10,
        percentage: 100,
        imported: 10,
      } ),
    } );
    const { container } = await renderPanel();

    await startImport( container );
    await act( async () => {
      jest.advanceTimersByTime( 3000 );
    } );
    expect( screen.getByText( 'Import complete' ) ).toBeTruthy();

    await act( async () => {
      fireEvent.click(
        screen.getByRole( 'button', { name: /Import more data/i } )
      );
    } );

    expect( screen.getByText( 'Import Data' ) ).toBeTruthy();
  } );

  // -----------------------------------------------------------------------
  // Export All ZIP.
  // -----------------------------------------------------------------------

  it( 'reviews, runs and reports a ZIP import per data type', async () => {
    const zipJob = ( status, parts ) =>
      jobFixture( {
        job_id: 'zip_1',
        type: 'all',
        status,
        errors: 1,
        percentage: 'completed' === status ? 100 : 50,
        parts,
      } );
    const donors = jobFixture( {
      type: 'donors',
      status: 'completed',
      imported: 3,
    } );
    const campaigns = jobFixture( {
      type: 'campaigns',
      imported: 0,
      errors: 1,
      error_details: [ { row: 2, message: 'No title.' } ],
    } );
    let status = zipJob( 'processing', [ donors, campaigns ] );

    mockRoutes( {
      'import/validate': {
        file_id: 'file_zip',
        filename: 'mission-export.zip',
        filesize: 2048,
        rows_detected: 10,
        rows_importable: 9,
        rows_skipped: 1,
        duplicates: 2,
        ignored_files: [ 'notes.txt' ],
        parts: [
          {
            type: 'donors',
            rows_importable: 5,
            rows_skipped: 0,
            duplicates: 2,
            rows_without_gateway_id: 0,
            warnings: [],
          },
          {
            type: 'campaigns',
            rows_importable: 4,
            rows_skipped: 1,
            duplicates: 0,
            rows_without_gateway_id: 0,
            warnings: [
              { row: 2, severity: 'error', message: 'Title is missing.' },
            ],
          },
        ],
      },
      'import/start': () => status,
      'import/status': () => status,
    } );
    const { container } = await renderPanel( 'all' );

    await selectFile( container, new File( [ 'x' ], 'mission-export.zip' ) );

    const rows = () =>
      [ ...container.querySelectorAll( 'tbody tr' ) ].map( ( row ) =>
        [ ...row.cells ].map( ( cell ) => cell.textContent )
      );
    expect( rows() ).toEqual( [
      [ 'Donors', '3', '2', '0' ],
      [ 'Campaigns', '4', '0', '1' ],
    ] );
    expect( screen.getByText( 'Campaigns, row 2:' ) ).toBeTruthy();
    expect( screen.getByText( /will be ignored: notes.txt/ ) ).toBeTruthy();

    await act( async () => {
      fireEvent.click(
        screen.getByRole( 'button', { name: 'Import 7 records' } )
      );
    } );
    expect( screen.getByText( 'Importing your campaigns' ) ).toBeTruthy();

    status = zipJob( 'completed', [
      donors,
      { ...campaigns, status: 'completed', imported: 4 },
    ] );
    await act( async () => {
      jest.advanceTimersByTime( 3000 );
    } );
    await act( async () => {
      jest.advanceTimersByTime( 3000 );
    } );

    expect( screen.getByText( 'Import complete' ) ).toBeTruthy();
    expect( rows() ).toEqual( [
      [ 'Donors', '3', '0', '0', '0' ],
      [ 'Campaigns', '4', '0', '0', '1' ],
    ] );
    expect( screen.getByText( 'No title.' ) ).toBeTruthy();
    expect(
      screen.getByRole( 'link', { name: 'Go to Dashboard' } )
    ).toBeTruthy();
  } );
} );
