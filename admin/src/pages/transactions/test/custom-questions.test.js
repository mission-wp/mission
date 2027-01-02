/* eslint-env jest */

import { parseChoices, parseQuestions } from '../custom-questions';

const questions = [
  { id: 'name', type: 'text', label: 'Prénom "usuel"' },
  { id: 'why', type: 'multiselect', label: 'L’école, pourquoi ?' },
];
const choices = [ 'santé', 'the "big" one' ];

// Same output as PHP's wp_json_encode().
const encode = ( value ) =>
  JSON.stringify( value ).replace(
    /[^\x00-\x7f]/g, // eslint-disable-line no-control-regex
    ( char ) => '\\u' + char.charCodeAt( 0 ).toString( 16 ).padStart( 4, '0' )
  );
const withoutBackslashes = ( json ) => json.replace( /\\/g, '' );

describe( 'custom form questions', () => {
  it( 'reads intact questions and choices', () => {
    expect( parseQuestions( encode( questions ) ) ).toEqual( questions );
    expect( parseChoices( encode( choices ) ) ).toEqual( choices );
    expect( parseQuestions( undefined ) ).toEqual( [] );
  } );

  it( 'repairs donations saved before 1.7.0', () => {
    expect(
      parseQuestions( withoutBackslashes( encode( questions ) ) )
    ).toEqual( questions );
    expect( parseChoices( withoutBackslashes( encode( choices ) ) ) ).toEqual(
      choices
    );
  } );

  it( 'leaves ordinary words and years alone', () => {
    const plain = [
      { id: 'a', type: 'text', label: 'Stuffed animal for menu2026?' },
    ];
    expect( parseQuestions( encode( plain ) ) ).toEqual( plain );
  } );
} );
