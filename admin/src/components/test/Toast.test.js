/* eslint-env jest */

import { useState } from '@wordpress/element';
import { render, screen, fireEvent, act } from '@testing-library/react';
import Toast, { TOAST_DURATION } from '../Toast';

function Page() {
  const [ notice, setNotice ] = useState( null );
  return (
    <>
      <button
        onClick={ () => setNotice( { type: 'success', message: 'Saved' } ) }
      >
        Save
      </button>
      <Toast notice={ notice } onDone={ () => setNotice( null ) } />
    </>
  );
}

const wait = ( ms ) => act( () => jest.advanceTimersByTime( ms ) );

beforeEach( () => jest.useFakeTimers() );
afterEach( () => jest.useRealTimers() );

test( 'a later message stays up as long as the first one', () => {
  render( <Page /> );

  for ( let i = 0; i < 2; i++ ) {
    fireEvent.click( screen.getByText( 'Save' ) );
    wait( TOAST_DURATION - 100 );
    expect( screen.getByText( 'Saved' ) ).toBeTruthy();

    wait( 200 );
    wait( 1000 );
    expect( screen.queryByText( 'Saved' ) ).toBeNull();
  }
} );
