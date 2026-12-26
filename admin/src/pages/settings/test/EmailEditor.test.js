/* eslint-env jest */

import { useState } from '@wordpress/element';
import { render, screen, fireEvent, act } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import EmailEditor from '../EmailEditor';

jest.mock(
  '@wordpress/api-fetch',
  () => ( { __esModule: true, default: jest.fn() } ),
  { virtual: true }
);

const EMAIL = {
  id: 'donation_receipt',
  name: 'Donation receipt',
  desc: '',
  defaultSubject: '',
  mergeTags: [],
};

let codeMirror;
let savedBody;

/**
 * Like CodeMirror 5: setValue() also fires "change", with origin "setValue".
 *
 * @param {HTMLTextAreaElement} textarea The textarea being replaced.
 * @return {Object} The editor.
 */
function fakeCodeMirror( textarea ) {
  let value = textarea.value;
  let listener = () => {};
  const set = ( next, origin ) => {
    value = next;
    listener( codeMirror, { origin } );
  };
  return {
    getValue: () => value,
    setValue: ( next ) => set( next, 'setValue' ),
    type: ( next ) => set( next, '+input' ),
    on: ( event, callback ) => ( listener = callback ),
    refresh: () => {},
    toTextArea: () => {},
  };
}

function Harness( { initialBody = '' } ) {
  const [ body, setBody ] = useState( initialBody );
  savedBody = body;
  return (
    <EmailEditor
      email={ EMAIL }
      subject=""
      body={ body }
      onSubjectChange={ () => {} }
      onBodyChange={ setBody }
      onClose={ () => {} }
    />
  );
}

beforeEach( () => {
  apiFetch.mockResolvedValue( { body: '<p>Default</p>' } );
  window.missiondpCodeEditor = { codemirror: {} };
  window.wp = {
    codeEditor: {
      initialize: ( textarea ) => {
        codeMirror = fakeCodeMirror( textarea );
        return { codemirror: codeMirror };
      },
    },
  };
} );

afterEach( () => {
  delete window.missiondpCodeEditor;
  delete window.wp;
} );

describe( 'EmailEditor', () => {
  it( 'does not turn the default template into custom HTML on opening', async () => {
    await act( async () => render( <Harness /> ) );

    expect( codeMirror.getValue() ).toBe( '<p>Default</p>' );
    expect( savedBody ).toBe( '' );
  } );

  it( 'stays on the default template after a reset', async () => {
    await act( async () => render( <Harness initialBody="<p>Mine</p>" /> ) );
    fireEvent.click( screen.getByText( 'Reset to default template' ) );

    expect( codeMirror.getValue() ).toBe( '<p>Default</p>' );
    expect( savedBody ).toBe( '' );
  } );

  it( 'keeps what the admin types', async () => {
    await act( async () => render( <Harness /> ) );
    act( () => codeMirror.type( '<p>Typed</p>' ) );

    expect( savedBody ).toBe( '<p>Typed</p>' );
  } );
} );
